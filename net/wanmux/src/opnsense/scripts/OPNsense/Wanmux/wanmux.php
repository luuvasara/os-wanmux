#!/usr/local/bin/php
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

/*
 *   wanmux.php parents   JSON {device: label} of Ethernet ports usable as parent (GUI dropdown)
 *   wanmux.php status    JSON of what exists against the settings
 *   wanmux.php check     health check (cron): rebuild missing/broken nodes, restart affected WANs
 */

require_once('config.inc');
require_once('util.inc');
require_once('interfaces.inc');
require_once('plugins.inc.d/wanmux.inc');

use OPNsense\Wanmux\Netgraph;

$cmd = $argv[1] ?? 'status';

switch ($cmd) {
    case 'parents':
        $assigned = [];
        foreach (legacy_config_get_interfaces(['virtual' => false]) as $ifname => $ifcfg) {
            $assigned[$ifcfg['if']] = !empty($ifcfg['descr']) ? $ifcfg['descr'] : strtoupper($ifname);
        }
        $out = [];
        foreach (get_interface_list() as $dev => $info) {
            /* our own devices (both epair ends), other epairs and eiface/netgraph ifnets are not ports */
            if (preg_match('/^(' . Netgraph::PREFIX . '\d+(ng)?|ngeth\d+|epair\d+[ab])$/', $dev)) {
                continue;
            }
            $label = sprintf('%s (%s)', $dev, $info['mac'] ?? '');
            if (isset($assigned[$dev])) {
                $label .= sprintf(' - assigned as %s', $assigned[$dev]);
            }
            $out[$dev] = $label;
        }
        echo json_encode($out) . PHP_EOL;
        break;
    case 'status':
        echo json_encode(Netgraph::status()) . PHP_EOL;
        break;
    case 'check':
        if (!wanmux_enabled()) {
            break;
        }
        $st = Netgraph::status();
        if ($st['healthy']) {
            break;
        }
        $broken = [];
        foreach ($st['devices'] as $name => $d) {
            if (!$d['ok']) {
                $broken[] = $name;
            }
        }
        syslog(LOG_WARNING, 'wanmux: health check found a problem (' .
            (empty($broken) ? 'bridge/parent' : implode(' ', $broken)) . '), repairing');
        wanmux_configure_do(false);
        break;
    default:
        echo "usage: wanmux.php parents|status|check\n";
        exit(1);
}
