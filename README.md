# os-wanmux

An OPNsense plugin for multi-WAN on a single port: it puts several virtual Ethernet interfaces
(`wmx0`, `wmx1`, ...) on one physical port, each with its own MAC address, so you can take several
DHCP WAN leases (several public IPv4 addresses) from one ISP line. Each one is set up like any
other WAN: DHCP, gateway, firewall rules, outbound NAT, port forwards.

## When you need it

Some ISPs give one public IPv4 address per MAC address they see on the line, up to a limit (for
example five). To use more than one of those addresses, the firewall has to show the ISP several
MAC addresses. The usual ways are a switch in front of the firewall that turns the MACs into
VLANs, or a second port per address. With this plugin the ISP cable (or the modem in bridge mode)
goes straight into one firewall port.

You do not need it if your ISP gives you a routed subnet or several addresses on one MAC; then
virtual IPs on a single WAN are the normal way.

## Why a plugin

OPNsense has no built-in way to run several untagged DHCP WANs on one port. Its interface types
(VLAN, LAGG, bridge, loopback, tunnels) give a port one MAC address on an untagged line, and a
per-interface MAC override changes that one MAC; there is no MACVLAN-style device that adds
more. VLANs can carry their own MACs, but only on a line that carries VLAN tags, and a bridge-mode
ISP line usually does not.

An earlier pull request for separate MAC addresses per VLAN, [opnsense/core#4774], was closed
unmerged in 2021. In the review a maintainer called it "a bit of an edge case, the question is how
this is supposed to work", and it was closed "in favour of" the feature issue [opnsense/core#5297]
"after internal discussion". The setup here is narrower still, so it lives in a plugin.

## Tested compatibility

Each `wmx` WAN is an ordinary OPNsense interface, so the usual multi-WAN features apply. Tested on
an OPNsense 26.7 VM (amd64, FreeBSD 15.1-RELEASE-p1) during development, 2026.11.26b to
2026.11.26i (2026.11.26j and k changed only the licence); `TESTING.md` says which test ran on which version, with method and numbers.

| Feature | Package tested | Result |
|---|---|---|
| Several DHCP WANs, each with its own MAC and lease (5 of 5; a 6th got none, as the server allowed) | core | works |
| Several WANs with the same gateway address (shared subnet) | core | works; leave the gateway address empty (see "Limits") |
| Outbound NAT (automatic): each WAN sends with its own address and MAC | core | works |
| Policy-based routing (gateway on a firewall rule) | core | works |
| Gateway groups, failover between tiers | core | works |
| Gateway groups, load balancing (equal tiers) | core | not tested separately; same mechanism as failover |
| Gateway monitoring per WAN | core | works, each probe leaves by its own WAN |
| Port forwards (inbound NAT) to every WAN address, replies by the same WAN (reply-to) | core | works |
| NAT reflection | core | works, with "Automatic outbound NAT for Reflection" for a server on the same LAN |
| DHCP lease renewal, ISP DHCP silent longer than the lease, cable-modem bootstrap lease | core (dhclient) | recovers on its own |
| DHCPv6 with prefix delegation per WAN | core (dhcp6c) | works if the ISP hands out per IAID (see "Limits") |
| Traffic shaping, CAKE on two WANs at once | os-cake 1.4.17 | works, 91-94 % of the set rate, low ping under load |
| Suricata IDS (pcap) and IPS (netmap) | suricata 8.0.6 | works; IPS runs in emulated netmap mode on these devices |
| NetFlow, Reporting: Insight per WAN | core (flowd 0.9.1, samplicator 1.3.8) | works, records match a vlan(4) WAN |
| UPnP / NAT-PMP | os-upnp 1.10 (miniupnpd 2.3.11) | works |
| Dynamic DNS | os-ddclient 1.34 (ddclient 3.11.2) | works, address taken from the `wmx` WAN |
| WireGuard out of a chosen WAN | core | works |
| Reboot, health-check repair of a deleted device | - | same MACs and leases, no console prompt |

Not tested: real hardware (only the VM), PPPoE, 1:1 NAT, CARP/HA, OPNsense versions other than
26.7.

## How it works

```
ISP cable -- port (promiscuous) --- [ng_bridge] --- wmx0ng ==epair== wmx0   MAC A  -> WAN, DHCP
                                                \-- wmx1ng ==epair== wmx1   MAC B  -> WAN, DHCP
                                                 \- ...
```

- The port's `ng_ether` node has its `lower` hook connected to a bridge: "When connected, all
  incoming packets are forwarded to this hook, instead of being passed to the kernel for upper
  layer processing" ([ng_ether(4)]). That is why the port itself cannot carry an interface.
  The plugin turns on promiscuous mode so frames for every virtual MAC get past the NIC's filter,
  and `setautosrc 0` ("the source address in outgoing packets is not modified", same page) so each
  WAN keeps its own source MAC.
- The port sits on the bridge's `uplink1` hook. `ng_bridge` does "not learn MAC addresses on
  uplink hooks", and frames for unknown MACs go to uplink hooks only ([ng_bridge(4)]), so unknown
  traffic goes to the ISP and never from one virtual WAN to another.
- Each WAN is one half of an [epair(4)] ("a pair of Ethernet-like software interfaces, which are
  connected back-to-back with a virtual cross-over cable"); the other half, `wmxNng`, is the one
  on the bridge. Because `wmxN` is an ordinary Ethernet interface with its own `ng_ether` node,
  OPNsense's own NetFlow capture attaches to it unchanged.
- The plugin registers `wmxN` as a device type, so the devices appear under
  **Interfaces: Assignments**, are created during boot right before OPNsense configures the
  interface on them, and keep the MAC set in the plugin (OPNsense 26.7
  `/usr/local/etc/inc/plugins.inc` `plugins_devices()`, `/usr/local/etc/inc/interfaces.inc`
  `interfaces_configure()`).
- A health check runs every minute while the plugin is enabled. It rebuilds a missing or
  detached device, puts a wrong MAC back and restarts the WANs on it; each repair is written to
  the system log as `wanmux: ...`.

## Install a release package

Each [release](https://github.com/luuvasara/os-wanmux/releases) carries the package built from
that tag and its SHA-256. The package is not signed; check the hash. Built for OPNsense 26.7
(amd64). As root on the firewall:

```sh
fetch https://github.com/luuvasara/os-wanmux/releases/download/v2026.11.26k/os-wanmux-devel-2026.11.26k.pkg
sha256 -q os-wanmux-devel-2026.11.26k.pkg   # compare with SHA256SUMS on the release page
pkg add os-wanmux-devel-2026.11.26k.pkg
/usr/local/opnsense/scripts/firmware/register.php install os-wanmux-devel
```

`register.php` records the plugin the way **System: Firmware: Plugins** does; without it that
page lists the plugin as "misconfigured". Updates are manual: install the next release's package
the same way. Installing changes nothing on the network until you enable the plugin.

## Build and install from source

OPNsense plugins are built inside an [opnsense/plugins] checkout, on an OPNsense system of the
version you target, using the checkout's `Mk/plugins.mk`. Build on a test VM or the firewall
itself; the steps below are the ones used for the release packages.

1. On the OPNsense system, as root, get the plugins tree (once):

   ```sh
   pkg install -y git
   git clone --depth 1 https://github.com/opnsense/plugins.git /usr/plugins
   ```

   OPNsense's own `opnsense-code plugins` does the same into the same place.

2. Copy this repository's `net/wanmux` into it, from a checkout on your computer (replace
   `firewall` with its address):

   ```sh
   tar -C net -cf - wanmux | ssh root@firewall 'tar -C /usr/plugins/net -xf - && chmod -R go-w /usr/plugins/net/wanmux'
   ```

   The package keeps the files' modes and its scripts run as root; the `chmod` makes sure nothing
   is group- or world-writable whatever umask the checkout was made under.

3. Either build and install in one step:

   ```sh
   cd /usr/plugins/net/wanmux && make upgrade
   /usr/local/opnsense/scripts/firmware/register.php install os-wanmux-devel
   ```

   or build a package file to install elsewhere (it lands in `work/pkg/`), then install it as in
   "Install a release package":

   ```sh
   cd /usr/plugins/net/wanmux && rm -rf work && make package && ls work/pkg/
   ```

A plugin built from a plugins checkout carries the `-devel` suffix (`PLUGIN_DEVEL=yes` in the
`Makefile`).

### Every change needs a new version

Bump `PLUGIN_VERSION` in `net/wanmux/Makefile` before every build that changes anything, even a
one-line fix. Versions are the date plus a letter (`2026.11.26k`, then `2026.11.26l`, or the next
day's `a`). Rebuilding and handing out a different package under a version that already exists
does not work:

- **pkg does not install it.** `pkg add` of a package whose name and version are already installed
  prints "the most recent version of os-wanmux-devel-2026.11.26i is already installed", installs
  nothing and still exits 0 (seen on OPNsense 26.7), so the old code stays without any error. Only
  `pkg add -f` ("Force the reinstallation of the package if already installed", [pkg-add(8)])
  replaces it. `pkg upgrade` and **System: Firmware** only act on packages that are "out of date"
  by version ([pkg-upgrade(8)]).
- **Nobody can tell the two apart.** A bug report says "2026.11.26k"; if two different builds carry
  that version, the report cannot be matched to the code.
- **The published checksum breaks.** A release lists the SHA-256 of its package. A rebuild is a
  different file, so it either fails that check or, if the checksum is replaced too, silently
  changes what people already verified.

## Configure

The page is **Interfaces: Devices: WAN multiplexer**. Every field has a help text with the
reason and an example.

Before you start, note the MAC address of your current WAN (**Interfaces: Overview**). The ISP
keys its leases by MAC, so giving that MAC to `wmx0` keeps your current public address.

1. **Free the port.** The ISP port must not carry an interface while the plugin uses it (see
   "How it works"); the plugin refuses to enable on an assigned port. If your WAN is on that port
   today, move the WAN interface to a placeholder: add a device under
   **Interfaces: Devices: Loopback**, then in **Interfaces: Assignments** set the WAN's device to
   it and Apply. Changing the device keeps the interface's rules, NAT and gateway settings. The
   WAN is offline from here until step 4.
2. **Enable the plugin.** Tick **Enable**, choose the **ISP port**, and add one row per address
   (the number gives the name `wmxN`; a new row gets a random locally administered MAC; for
   `wmx0` enter the MAC noted above). Press **Apply**. **Live state** at the bottom shows each
   device, whether it is on the bridge, its MAC and its address.
3. **Wait about 30 seconds.** OPNsense caches the list of assignable devices for 30 seconds
   (`cache_ttl:30` of `[list.assign-opts]` in
   `/usr/local/opnsense/service/conf/actions.d/actions_interface.conf`, 26.7), so new devices
   show up in the next step after that.
4. **Assign the devices.** In **Interfaces: Assignments** set the WAN's device to `wmx0`, add
   `wmx1`, `wmx2`, ... as new interfaces, set their IPv4 configuration type to DHCP, and Apply.
   Then delete the loopback device. More on assignments: [OPNsense: Interface configuration].
5. **Send traffic out of the WAN you want.** Each WAN gets its own gateway. Policy-based routing
   (a gateway on a firewall rule) or gateway groups pick the WAN for outgoing traffic. Replies to
   inbound traffic leave by the WAN it came in on without that, because OPNsense adds reply-to
   rules for DHCP WANs ([OPNsense: Interface configuration], note at the top). Step-by-step
   guides:
   [OPNsense: Multi WAN how-to], [lan.surf: OPNsense Multi-WAN Failover],
   [chrisbeckman.dev: How to configure OPNsense multi-WAN failover].

Set the MAC in the plugin, not with the interface's own "MAC address" override: the plugin
registers its devices with `spoofmac` off, so OPNsense leaves their MAC alone instead of
writing the hardware address back (`interfaces.inc` `interface_configure()`, 26.7).

## Limits and known behaviour

- **Throughput is lower than with VLANs.** Each frame passes the bridge node, a second
  `ng_ether` node and the epair instead of one vlan(4) tag operation. On the test VM, TCP through
  a `wmx` WAN reached about 65-75 % of the same test through a vlan(4) WAN (`TESTING.md`). That
  was over 1 Gbit/s in both directions, but measure on your own hardware if your line is fast.
- **NetFlow (Reporting: Insight) gives egress records the routing table's interface.** For an
  egress record `ng_netflow` fills the output interface by a "radix lookup on destination (which
  fills egress interface id, destination mask and gateway)" ([ng_netflow(4)], `setconfig`). A
  flow sent out of a WAN by a policy rule is therefore recorded with the default route's
  interface as its output interface; the input side is attributed to the right WAN. The same
  happens with vlan(4) WANs; it is not specific to this plugin.
- **Several DHCP gateways: leave the gateway address empty.** If you edit the gateways OPNsense
  creates for the DHCP WANs (for example to set a monitor IP), leave **IP Address** empty. The
  field must be unique (`UniqueConstraint`, "This gateway IP address already exists." in
  `/usr/local/opnsense/mvc/app/models/OPNsense/Routing/Gateways.xml`, 26.7), so the literal
  value `dynamic` is accepted once and refused on the second gateway (see also
  [opnsense/core#11011]).
- **DHCPv6 uses one DUID for all WANs.** OPNsense runs a single `dhcp6c` for every interface
  ("prepare single instance of dhcp6c", `interfaces.inc`, 26.7) with one DUID
  (**Interfaces: Settings**, `/var/db/dhcp6c_duid`) and a separate IAID per interface. Each WAN
  gets its own address and prefix only if the ISP's DHCPv6 server hands them out per IAID; a
  server that keys on the DUID alone gives one.
- **The ISP's MAC limit still applies.** A device beyond the limit simply gets no lease; it does
  no harm to the others. A disabled row is removed from the system on Apply; the ISP may count
  its MAC until the lease it handed out expires.
- **Uninstalling leaves the devices until the next reboot, and a reboot with `wmx` WANs still
  assigned stops at the console.** After `pkg delete` the plugin no longer registers its device
  type, so at boot OPNsense finds assigned devices that do not exist and waits at the console's
  interface assignment prompt (`is_interface_mismatch()` in `/usr/local/etc/inc/console.inc`,
  26.7). See "Remove".
- **The port is in promiscuous mode** while the plugin is enabled; it receives every frame on the
  ISP line. Disable and Apply takes that back.

## Remove

1. Move the WANs off the `wmx` devices in **Interfaces: Assignments**, to a loopback placeholder
   as in Configure step 1 (or delete those interfaces), and Apply. While the plugin is enabled
   the ISP port is not offered there (the plugin excludes it from the assignment list).
2. On the plugin page untick **Enable** and press **Apply**: this removes every `wmx` device,
   the bridge, the promiscuous mode and the health-check cron job. The settings stay, as with
   every OPNsense plugin. The WAN can now go back to the port.
3. Uninstall, in the order OPNsense's own plugin removal uses
   (`/usr/local/opnsense/scripts/firmware/remove.sh`: package first, then `register.php`):

   ```sh
   pkg delete -y os-wanmux-devel
   /usr/local/opnsense/scripts/firmware/register.php remove os-wanmux-devel
   ```

## Testing

How it was tested, with the results: `TESTING.md`.

## Security and contributing

See `SECURITY.md` for how to report a vulnerability and `CONTRIBUTING.md` for changes.

## Licence

GNU General Public License v3.0 or later (GPL-3.0-or-later), see `LICENSE`. You may use it
commercially, change it and pass it on; if you distribute it or a changed version, you must
keep the copyright and licence notices and make the source code available under the same
licence ([GNU: GPL-3.0 quick guide]).

[GNU: GPL-3.0 quick guide]: https://www.gnu.org/licenses/quick-guide-gplv3.html

[ng_ether(4)]: https://man.freebsd.org/cgi/man.cgi?query=ng_ether&sektion=4&manpath=FreeBSD+15.0-RELEASE
[ng_bridge(4)]: https://man.freebsd.org/cgi/man.cgi?query=ng_bridge&sektion=4&manpath=FreeBSD+15.0-RELEASE
[epair(4)]: https://man.freebsd.org/cgi/man.cgi?query=epair&sektion=4&manpath=FreeBSD+15.0-RELEASE
[ng_netflow(4)]: https://man.freebsd.org/cgi/man.cgi?query=ng_netflow&sektion=4&manpath=FreeBSD+15.0-RELEASE
[opnsense/core#11011]: https://github.com/opnsense/core/issues/11011
[opnsense/core#4774]: https://github.com/opnsense/core/pull/4774
[opnsense/plugins]: https://github.com/opnsense/plugins
[pkg-add(8)]: https://man.freebsd.org/cgi/man.cgi?query=pkg-add&sektion=8&manpath=FreeBSD+15.0-RELEASE+and+Ports
[pkg-upgrade(8)]: https://man.freebsd.org/cgi/man.cgi?query=pkg-upgrade&sektion=8&manpath=FreeBSD+15.0-RELEASE+and+Ports
[opnsense/core#5297]: https://github.com/opnsense/core/issues/5297
[OPNsense: Interface configuration]: https://docs.opnsense.org/manual/interfaces.html
[OPNsense: Multi WAN how-to]: https://docs.opnsense.org/manual/how-tos/multiwan.html
[lan.surf: OPNsense Multi-WAN Failover]: https://lan.surf/home-networking/opnsense-multi-wan-failover-that-actually-works-gateway-groups-sticky-connection/
[chrisbeckman.dev: How to configure OPNsense multi-WAN failover]: https://chrisbeckman.dev/posts/opnsense-multi-wan-failover/
