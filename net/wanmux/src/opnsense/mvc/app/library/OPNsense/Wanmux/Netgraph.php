<?php

/*
 * Copyright (C) 2026 os-wanmux contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace OPNsense\Wanmux;

/**
 * Builds and checks the netgraph topology (FreeBSD 15 manual pages):
 *
 *   <parent>:lower --- uplink1 [ng_bridge "wanmux_<parent>"] link<N+1> --- lower [ng_ether "wmx<N>ng"]
 *       ifnet wmx<N>ng ==epair(4)== ifnet wmx<N>  (the OPNsense WAN; its own ng_ether node "wmx<N>"
 *                                                   stays free for OPNsense's NetFlow)
 *
 * ng_ether(4): with "lower" connected, every frame received on the port goes to the hook instead of
 *   the host stack, and frames written to "lower" are transmitted; "setpromisc 1" lets frames for the
 *   virtual MACs past the NIC filter; "setautosrc 0" ("the source address in outgoing packets is not
 *   modified") keeps each virtual interface's own source MAC.
 * ng_bridge(4): MACs are not learned on "uplink" hooks, and when the first hook is an uplink, frames
 *   for unknown MACs go only to uplinks (the ISP side), never between virtual interfaces.
 * epair(4): "a pair of Ethernet-like software interfaces, which are connected back-to-back with a
 *   virtual cross-over cable";
 *   we rename epairXa to wmx<N> and epairXb to wmx<N>ng.
 *
 * Why epair and not ng_eiface (2026.11.26b): OPNsense's NetFlow (/usr/local/etc/rc.d/netflow,
 * netflow_setup_interface) hangs ng_netflow on the device's ng_ether node ("ngctl mkpeer <if>: netflow
 * lower ..."), and the kernel never creates an ng_ether node for an ng_eiface ifnet (sys/netgraph/
 * ng_ether.c, ng_ether_attach: "This should prevent ether nodes to become attached to eiface nodes").
 * An epair end is an ordinary Ethernet ifnet, so ng_ether attaches and NetFlow works unchanged.
 * The "ng" suffix keeps wmx<N>ng out of OPNsense's interface lists: get_interface_list() skips names
 * whose non-digit parts include an entry of interfaces_virtual_patterns() ("ng"), interfaces.lib.inc.
 */
class Netgraph
{
    const PREFIX = 'wmx';

    /** @var string[] log of commands that failed during the last call */
    public static $errors = [];

    public static function deviceName($id)
    {
        return self::PREFIX . (int)$id;
    }

    /** the epair end (and its ng_ether node) that faces the bridge */
    private static function nodeName($device)
    {
        return $device . 'ng';
    }

    /** ng_eiface node name used up to 2026.11.26b, removed on upgrade */
    private static function legacyNodeName($device)
    {
        return $device . '_ng';
    }

    public static function bridgeName($parent)
    {
        return 'wanmux_' . preg_replace('/[^A-Za-z0-9_]/', '_', $parent);
    }

    /**
     * settings from the model: ['enabled' => bool, 'parent' => string, 'devices' => [name => [mac, descr]]]
     */
    public static function settings()
    {
        $mdl = new Wanmux();
        $out = [
            'enabled' => (string)$mdl->general->enabled == '1',
            'parent' => (string)$mdl->general->parent,
            'devices' => [],
        ];
        foreach ($mdl->devices->device->iterateItems() as $dev) {
            if ((string)$dev->enabled != '1') {
                continue;
            }
            $out['devices'][self::deviceName((string)$dev->deviceId)] = [
                'id' => (int)(string)$dev->deviceId,
                'mac' => strtolower((string)$dev->mac),
                'descr' => (string)$dev->description,
            ];
        }
        return $out;
    }

    private static function run($cmd, $args = [])
    {
        $line = vsprintf($cmd, array_map('escapeshellarg', $args));
        $output = [];
        $rc = 0;
        exec($line . ' 2>&1', $output, $rc);
        if ($rc != 0) {
            self::$errors[] = sprintf('%s: rc=%d %s', $line, $rc, implode(' ', $output));
        }
        return [$rc, $output];
    }

    private static function quiet($cmd, $args = [])
    {
        $line = vsprintf($cmd, array_map('escapeshellarg', $args));
        $output = [];
        $rc = 0;
        exec($line . ' 2>&1', $output, $rc);
        return [$rc, $output];
    }

    public static function ifExists($name)
    {
        return self::quiet('/sbin/ifconfig %s', [$name])[0] == 0;
    }

    private static function nodeExists($node)
    {
        return self::quiet('/usr/sbin/ngctl info %s', [$node . ':'])[0] == 0;
    }

    private static function ifMac($name)
    {
        foreach (self::quiet('/sbin/ifconfig %s ether', [$name])[1] as $line) {
            if (preg_match('/^\s+ether\s+([0-9a-f:]{17})/', $line, $m)) {
                return strtolower($m[1]);
            }
        }
        return '';
    }

    /** peer bridge of the "lower" hook of the bridge-side ng_ether node, or '' */
    private static function eifacePeer($node)
    {
        foreach (self::quiet('/usr/sbin/ngctl show %s', [$node . ':'])[1] as $line) {
            if (preg_match('/^\s+lower\s+(\S+)\s+bridge\s+/', $line, $m)) {
                return $m[1];
            }
        }
        return '';
    }

    /** is $device one half of an epair whose other half is our bridge-side ifnet? */
    private static function isEpair($device)
    {
        return self::ifExists($device) && self::ifExists(self::nodeName($device));
    }

    /**
     * NetFlow nodes OPNsense's rc.d/netflow made for $device (netflow_<if>, ksocket_netflow_<if>).
     * Shut down before the ifnet goes away, otherwise the netflow node outlives it (its ksocket hook
     * keeps it alive) and "netflow start" then reports "already running" and skips every interface.
     */
    private static function dropNetflow($device)
    {
        if (self::nodeExists('netflow_' . $device)) {
            self::run('/usr/sbin/ngctl shutdown %s', ['netflow_' . $device . ':']);
        }
    }

    /** is OPNsense's NetFlow capture running and configured for $device? (/usr/local/etc/netflow.conf) */
    public static function netflowWants($device)
    {
        $conf = @file_get_contents('/usr/local/etc/netflow.conf');
        if ($conf === false || !preg_match('/^netflow_interfaces="([^"]*)"/m', $conf, $m)) {
            return false;
        }
        if (!in_array($device, preg_split('/\s+/', trim($m[1])))) {
            return false;
        }
        foreach (self::quiet('/usr/sbin/ngctl list')[1] as $line) {
            if (preg_match('/Type:\s+netflow\s/', $line)) {
                return true;
            }
        }
        return false;
    }

    /** the port on the "uplink1" hook of one of our bridges (the parent it was built on), or '' */
    private static function bridgeUplink($bridge)
    {
        foreach (self::quiet('/usr/sbin/ngctl show %s', [$bridge . ':'])[1] as $line) {
            if (preg_match('/^\s+uplink1\s+(\S+)\s+ether\s+/', $line, $m)) {
                return $m[1];
            }
        }
        return '';
    }

    /**
     * Shut down one of our bridges and take back the promiscuous mode we asked for on its port.
     * ng_ether(4) "setpromisc" only adds or removes this node's own request (ifpromisc(9) counts
     * them), so a port another program also put in promiscuous mode stays so.
     */
    private static function dropBridge($bridge)
    {
        $port = self::bridgeUplink($bridge);
        self::run('/usr/sbin/ngctl shutdown %s', [$bridge . ':']);
        if ($port != '' && self::nodeExists($port)) {
            self::quiet('/usr/sbin/ngctl msg %s setpromisc 0', [$port . ':']);
        }
    }

    /** names of all bridge nodes this plugin owns */
    private static function ownBridges()
    {
        $res = [];
        foreach (self::quiet('/usr/sbin/ngctl list')[1] as $line) {
            if (preg_match('/Name:\s+(wanmux_\S+)\s+Type:\s+bridge/', $line, $m)) {
                $res[] = $m[1];
            }
        }
        return $res;
    }

    /** all existing ifnets named wmx<N> */
    private static function ownDevices()
    {
        $res = [];
        foreach (explode(' ', trim(self::quiet('/sbin/ifconfig -l')[1][0] ?? '')) as $ifname) {
            if (preg_match('/^' . self::PREFIX . '\d+$/', $ifname)) {
                $res[] = $ifname;
            } elseif (preg_match('/^(' . self::PREFIX . '\d+)ng$/', $ifname, $m) && !in_array($m[1], $res)) {
                /* half a pair left behind: listed under its WAN name so it gets cleaned up */
                $res[] = $m[1];
            }
        }
        return $res;
    }

    private static function destroyDevice($device)
    {
        self::dropNetflow($device);
        if (self::nodeExists(self::legacyNodeName($device))) {
            /* 2026.11.26b ng_eiface device: shutting the node down destroys its ifnet */
            self::run('/usr/sbin/ngctl shutdown %s', [self::legacyNodeName($device) . ':']);
        }
        if (self::ifExists($device)) {
            /* destroying one end of an epair destroys both (epair(4)) */
            self::run('/sbin/ifconfig %s destroy', [$device]);
        } elseif (self::ifExists(self::nodeName($device))) {
            self::run('/sbin/ifconfig %s destroy', [self::nodeName($device)]);
        }
    }

    /**
     * Remove every node this plugin created and release the parent port.
     * @return string[] removed devices
     */
    public static function teardown()
    {
        $removed = [];
        foreach (self::ownDevices() as $device) {
            self::destroyDevice($device);
            $removed[] = $device;
        }
        foreach (self::ownBridges() as $bridge) {
            self::dropBridge($bridge);
        }
        return $removed;
    }

    /**
     * Create or repair the topology. With $only set, touch just that device (used by OPNsense's
     * device hook while it configures interfaces) and never remove anything.
     * @return array ['created' => [], 'changed' => [], 'removed' => [], 'errors' => []]
     */
    public static function apply($only = null)
    {
        self::$errors = [];
        $res = ['created' => [], 'changed' => [], 'removed' => [], 'errors' => []];
        $cfg = self::settings();
        $parent = $cfg['parent'];

        if (!$cfg['enabled'] || $parent == '') {
            if ($only === null) {
                $res['removed'] = self::teardown();
            }
            return $res;
        }
        if (!self::ifExists($parent)) {
            $res['errors'][] = sprintf('parent interface %s does not exist', $parent);
            return $res;
        }
        foreach (['ng_ether' => 'ng_ether', 'ng_bridge' => 'ng_bridge', 'if_epair' => 'if_epair'] as $kmod => $file) {
            if (self::quiet('/sbin/kldstat -q -m %s', [$kmod])[0] != 0) {
                self::run('/sbin/kldload %s', [$file]);
            }
        }
        $bridge = self::bridgeName($parent);

        /* a bridge left over from another parent port goes first (parent changed in the GUI) */
        if ($only === null) {
            foreach (self::ownBridges() as $other) {
                if ($other != $bridge) {
                    self::dropBridge($other);
                }
            }
        }

        self::run('/sbin/ifconfig %s up', [$parent]);
        if (!self::nodeExists($bridge)) {
            self::run('/usr/sbin/ngctl mkpeer %s bridge lower uplink1', [$parent . ':']);
            self::run('/usr/sbin/ngctl name %s %s', [$parent . ':lower', $bridge]);
        }
        self::run('/usr/sbin/ngctl msg %s setpromisc 1', [$parent . ':']);
        self::run('/usr/sbin/ngctl msg %s setautosrc 0', [$parent . ':']);

        foreach ($cfg['devices'] as $device => $dev) {
            if ($only !== null && $only != $device) {
                continue;
            }
            $node = self::nodeName($device);
            $hook = 'link' . ($dev['id'] + 1);
            if (!self::isEpair($device)) {
                /* missing, half a pair, or a 2026.11.26b ng_eiface device: start clean */
                self::destroyDevice($device);
                [$rc, $out] = self::run('/sbin/ifconfig epair create');
                $a = trim($out[0] ?? '');
                if ($rc != 0 || !preg_match('/^epair\d+a$/', $a)) {
                    $res['errors'][] = sprintf('%s: could not create an epair (%s)', $device, $a);
                    continue;
                }
                $b = substr($a, 0, -1) . 'b';
                self::run('/sbin/ifconfig %s name %s', [$b, $node]);
                self::run('/sbin/ifconfig %s name %s', [$a, $device]);
                $res['created'][] = $device;
            }
            if (self::eifacePeer($node) != $bridge) {
                /* new pair, or the bridge was rebuilt (or the parent changed) */
                self::quiet('/usr/sbin/ngctl rmhook %s lower', [$node . ':']);
                self::run('/usr/sbin/ngctl connect %s %s %s lower', [$bridge . ':', $node . ':', $hook]);
                if (!in_array($device, $res['created'])) {
                    $res['changed'][] = $device;
                }
            }
            /* frames from the WAN side reach the bridge whatever their destination, and leave with the
             * WAN's own source MAC (ng_ether(4) setpromisc / setautosrc) */
            self::run('/usr/sbin/ngctl msg %s setpromisc 1', [$node . ':']);
            self::run('/usr/sbin/ngctl msg %s setautosrc 0', [$node . ':']);
            self::run('/sbin/ifconfig %s up', [$node]);
            if (self::ifMac($device) != $dev['mac']) {
                self::run('/sbin/ifconfig %s ether %s', [$device, $dev['mac']]);
                if (!in_array($device, $res['created'])) {
                    $res['changed'][] = $device;
                }
            }
            self::run('/sbin/ifconfig %s up', [$device]);
        }

        if ($only === null) {
            foreach (self::ownDevices() as $device) {
                if (!isset($cfg['devices'][$device])) {
                    self::destroyDevice($device);
                    $res['removed'][] = $device;
                }
            }
        }
        $res['changed'] = array_values(array_unique($res['changed']));
        $res['errors'] = array_merge($res['errors'], self::$errors);
        return $res;
    }

    /**
     * Read-only view of what exists against what is configured.
     */
    public static function status()
    {
        $cfg = self::settings();
        $parent = $cfg['parent'];
        $bridge = $parent != '' ? self::bridgeName($parent) : '';
        $out = [
            'enabled' => $cfg['enabled'],
            'parent' => $parent,
            'parent_exists' => $parent != '' && self::ifExists($parent),
            'bridge' => $bridge,
            'bridge_exists' => $bridge != '' && self::nodeExists($bridge),
            'promisc' => null,
            'devices' => [],
            'healthy' => true,
        ];
        if ($out['parent_exists'] && self::nodeExists($parent)) {
            foreach (self::quiet('/usr/sbin/ngctl msg %s getpromisc', [$parent . ':'])[1] as $line) {
                if (preg_match('/Args:\s+(\d+)/', $line, $m)) {
                    $out['promisc'] = $m[1] == '1';
                }
            }
        }
        foreach ($cfg['devices'] as $device => $dev) {
            $exists = self::ifExists($device);
            $mac = $exists ? self::ifMac($device) : '';
            $linked = $exists && self::eifacePeer(self::nodeName($device)) == $bridge;
            $ipv4 = '';
            if ($exists) {
                foreach (self::quiet('/sbin/ifconfig %s inet', [$device])[1] as $line) {
                    if (preg_match('/^\s+inet\s+(\S+)/', $line, $m)) {
                        $ipv4 = $m[1];
                        break;
                    }
                }
            }
            $ok = $exists && $linked && $mac == $dev['mac'];
            $out['devices'][$device] = [
                'mac' => $dev['mac'], 'mac_actual' => $mac, 'exists' => $exists, 'linked' => $linked,
                'ipv4' => $ipv4, 'descr' => $dev['descr'], 'ok' => $ok,
            ];
            if (!$ok) {
                $out['healthy'] = false;
            }
        }
        if ($cfg['enabled'] && (!$out['bridge_exists'] || $out['promisc'] === false)) {
            $out['healthy'] = false;
        }
        return $out;
    }
}
