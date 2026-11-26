# Security

The plugin runs as root on a firewall (configd actions, a one-minute cron health check, a boot-time device
hook) and it sits on the ISP-facing port, so treat a bug in it as a possible security problem.

## Reporting a vulnerability

Use GitHub's private vulnerability reporting: the **Security** tab of this repository,
**Report a vulnerability**. Please do not open a public issue for something that could be
exploited. Say which file and version (`PLUGIN_VERSION` in `net/wanmux/Makefile`) you looked at,
how to reproduce it, and what an attacker gains.

## Scope notes

- The ISP port is in promiscuous mode while the plugin is enabled; that is intended. A way to get
  frames from the ISP side to the firewall's own stack other than through a `wmx` interface's
  normal input path, or from one `wmx` WAN to another inside the bridge, is in scope.
- Findings that apply to OPNsense core or to FreeBSD netgraph belong to those projects.
