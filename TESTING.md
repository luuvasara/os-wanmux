# Testing

Written: 2026-11-26. How os-wanmux was tested and what was found. The lab scripts and full lab
notes are not published (they describe the test host); this file keeps the methods and results.

## Environment

- One throw-away OPNsense 26.7 VM (amd64, FreeBSD 15.1, 2 vCPUs). Its LAN and its "ISP cable" are
  bridges inside network namespaces on a Linux host; no physical NIC is involved. A third NIC
  (QEMU user-mode networking) is used only for package downloads.
- A fake ISP on the cable side: a DHCP server capped at five leases (one per MAC), an HTTP echo
  server and iperf3. Two modes: one subnet per lease, and a mode where the first MAC gets an
  address in its own subnet and every other MAC an address in one shared subnet with one gateway
  (several WANs with the same gateway address is the case that needs care in OPNsense).
- A comparison setup: the same five MACs as vlan(4) interfaces on a tagged trunk whose tags are
  removed into the same ISP segment, i.e. the "switch in front of the firewall" way. Most tests
  ran on both.
- For IPv6, a Kea DHCPv6 server on the ISP segment handing out addresses and /56 prefixes.

Versions: "Basic function", "DHCP behaviour", "IPv6" and "Features" ran on 2026.11.26b, when each
WAN was an `ng_eiface` device; 2026.11.26c replaced those with epair halves (see "NetFlow"). On the
epair devices the NetFlow, CAKE and Suricata IPS tests, the reboot, the health-check repair and the
install, setup and removal tests were run again; the other feature tests were not.

## Basic function

| Test | wmx (plugin) | vlan(4) |
|---|---|---|
| Five leases (one own subnet + four in a shared subnet) | yes | yes |
| A sixth device gets no lease; the five others are unaffected | yes | - |
| One connected route for the shared subnet | yes | yes |
| Outgoing traffic per WAN by policy rule: the SYN at the ISP carries that WAN's MAC and address | yes | yes |
| Inbound ping and port forward to every WAN address, reply leaves by the same WAN | yes | yes |
| Gateway monitors with distinct monitor IPs, each probe leaves by its own WAN | yes | yes |
| ARP log lines with `log_arp_wrong_iface=1` and `log_arp_movements=1` | 0 | 0 |
| Reboot: devices built before their interfaces, same MACs and leases, no console prompt | yes | - |
| Health check: a deleted device is rebuilt within a minute and its WAN gets its lease back | yes | - |

## DHCP behaviour

| Test | Result |
|---|---|
| Renewal with 2-minute leases | stable |
| DHCP server silent for 200 s (longer than the lease) | all five back with the same addresses 23 s after it returned, no action needed |
| Cable-modem style bootstrap (a private /24 for 30 s, then the real server) | WANs took the private addresses, all back about 98 s after the real server returned, no action needed |

While the server is silent `dhclient` may keep using a recorded lease that has not expired:
"old leases ... which have not yet expired are tested, and if they are determined to be valid,
they are used until either they expire or the DHCP server becomes available"
([dhclient(8)](https://man.freebsd.org/cgi/man.cgi?query=dhclient&sektion=8&manpath=FreeBSD+15.0-RELEASE)).

## IPv6

Two WANs set to DHCPv6 with a /56 request each got an address and a /56. OPNsense runs one
`dhcp6c` with one DUID and a separate IAID per interface, so this works with a server that hands
out per IAID, as Kea does (see "Limits" in `README.md`).

## Features used on top of the WANs

| Feature | Result |
|---|---|
| Port forward + NAT reflection | works (needs "Automatic outbound NAT for Reflection" for a server on the same LAN) |
| Gateway group failover | tier 1 down -> traffic via tier 2, back after recovery, both WANs with the same gateway address |
| UPnP/NAT-PMP (miniupnpd) on a wmx WAN | mapping made and reachable from the ISP side (miniupnpd refuses private WAN addresses, so the test used a public-looking one) |
| Dynamic DNS (os-ddclient, native backend) | address taken from the wmx WAN, update sent |
| WireGuard out of a chosen WAN (static route) | handshake and tunnel ping |
| Suricata IDS (pcap) | alert on the wmx interface |
| Suricata IPS (netmap) | alert and drop on the wmx interface |
| CAKE (os-cake) on two wmx WANs at once, line with a large buffer | 94 % of the set rate (the configured 42-byte overhead), ping under load 5.5-5.9 ms instead of 81-151 ms unshaped |
| NetFlow + Insight | see below |

## NetFlow and Insight

OPNsense's `/usr/local/etc/rc.d/netflow` attaches `ng_netflow` to the capture interface's
`ng_ether` node. Up to 2026.11.26b each WAN was an `ng_eiface`, which never gets an `ng_ether`
node (`sys/netgraph/ng_ether.c`, `ng_ether_attach`: "This should prevent ether nodes to become
attached to eiface nodes"), so NetFlow did not attach. Since 2026.11.26c each WAN is an epair
half and OPNsense's own script works unchanged. Same traffic through a wmx WAN and through a
vlan(4) WAN (HTTP 2 MB download, iperf3 3 MB upload), collector flowd:

| Check | wmx | vlan(4) |
|---|---|---|
| Egress-only capture on the WAN: WAN record = LAN record of the same flow (upload) | 2210 pkt / 3 284 380 B both | 2194 pkt / 3 260 368 B both |
| Download recorded on the LAN with the WAN as input interface | 1402 pkt / 2 094 749 B | 1386 pkt / 2 072 197 B |
| Ingress+egress capture: WAN ingress record = LAN record (download) | 1383 pkt / 2 069 145 B both | 1386 pkt / 2 072 197 B both |
| Insight interface totals, "in" | 26.3 MB | 25.6 MB |
| NetFlow off (negative control, collector running) | 0 records | 0 records |

The output interface of egress records follows the routing table on both (see "Limits" in
`README.md`). Small flows are exported when an export datagram fills up, so a quiet WAN shows its
flows late.

After `rc.d/netflow restart`, a plugin Apply, an interface reconfigure, a deleted and rebuilt
device (health check) and a reboot there were always exactly the expected netflow and ksocket
nodes, `ng_netflow` sat on the device's hooks and its counter rose with traffic.

With NetFlow on, CAKE on two wmx WANs reached 91-92 % of the set rate with 6.7-7.1 ms ping under
load, and Suricata IPS (netmap) still alerted and dropped.

## Throughput (VM)

iperf3 -P4, 10 s, mean of 3 runs, Mbit/s:

| | wmx up | wmx down | vlan(4) up | vlan(4) down |
|---|---|---|---|---|
| NetFlow off | 1221 | 1245 | 1888 | 1688 |
| NetFlow on | 959 | 1107 | 1475 | 1342 |

A VM with emulated NICs and no offloads; the ratio is the useful number, not the absolute rate.
With Suricata IPS in netmap mode (2026.11.26b, `ng_eiface` devices) the VM reached 502/383 Mbit/s
against 1418/1838 without it. Neither `ng_eiface` nor epair is in netmap(4)'s list of drivers with
native support, so netmap runs emulated there ("Performance is inferior to native netmap mode",
[netmap(4)](https://man.freebsd.org/cgi/man.cgi?query=netmap&sektion=4&manpath=FreeBSD+15.0-RELEASE)).

## Install, setup and removal (2026.11.26g-i)

| Test | Result |
|---|---|
| `pkg add` of the release package, `register.php install` | installed and recorded in the configuration's plugin list (`system/firmware/plugins`); 16 files `-rw-r--r--`, 1 `-rwxr-xr-x`, nothing group- or world-writable |
| Install from source (`make upgrade` + `register.php install`) | same package installed |
| First setup with the WAN on the ISP port (README "Configure"): WAN to a loopback, enable, WAN to `wmx0` | `wmx0` got the WAN's lease; the loopback removed afterwards |
| Enable while the port is still assigned | refused with the message naming the interface |
| Disable + Apply | every device, the bridge, the promiscuous flag and the cron job gone; re-enable brings the same leases back |
| `pkg delete` + `register.php remove` with the plugin enabled | plugin unregistered; devices and the cron line stay until the next reboot (see "Remove" in `README.md`) |

## Page failure paths

A browser test intercepts the plugin's API calls: a failing status call shows "Could not read the
state" (not "Disabled"), a failing Apply opens an error dialog with the backend's answer, and an
"ok" Apply opens none (negative control). No script errors on the page.

## Defects found during testing

| Version | Defect | Fix |
|---|---|---|
| 2026.11.26c | NetFlow could not attach to `ng_eiface` devices | devices are epair halves |
| 2026.11.26d | health check crashed in `interfaces_restart_by_device()` (`system.inc` not loaded outside pluginctl) | loaded explicitly |
| 2026.11.26e | `mwexec()` does not exist in OPNsense 26.7 | `mwexecf()` |
| 2026.11.26g | disabling left the port in promiscuous mode; a failed Apply or status call was not shown; package description still named ng_eiface | fixed |
| 2026.11.26h | Enable on an assigned port was accepted when the port had been chosen in an earlier save | the check runs on every save while enabled |
