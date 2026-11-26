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
 * OPNsense hooks (OPNsense 26.7 core):
 *  - wanmux_devices(): read by plugins_devices() (plugins.inc). Its entries
 *      * appear in Interfaces: Assignments in their own group (list_assign_options.php),
 *      * are skipped by is_interface_mismatch() because they are "volatile" (console.inc), so a
 *        missing wmx device never stops the boot at the console assignment prompt,
 *      * get their "function" called by interfaces_configure() / interface_configure() before the
 *        interface on top of them is configured (interfaces.inc),
 *      * keep the MAC we set: "spoofmac" false makes interface_configure() leave the MAC alone
 *        instead of putting the device's hwaddr back (interfaces.inc),
 *      * "exclude" removes the parent port from the assignment list.
 *  - wanmux_configure(): "pluginctl -c wanmux" (configd "wanmux reconfigure", the GUI Apply).
 *  - wanmux_cron(): a one-minute health check while enabled.
 */

use OPNsense\Wanmux\Netgraph;

function wanmux_enabled()
{
    return (string)(new \OPNsense\Wanmux\Wanmux())->general->enabled == '1';
}

function wanmux_configure()
{
    return [
        'wanmux' => ['wanmux_configure_do'],
    ];
}

function wanmux_devices()
{
    $mdl = new \OPNsense\Wanmux\Wanmux();
    $parent = (string)$mdl->general->parent;
    $names = [];
    if ((string)$mdl->general->enabled == '1' && $parent != '') {
        foreach ($mdl->devices->device->iterateItems() as $dev) {
            if ((string)$dev->enabled != '1') {
                continue;
            }
            $name = Netgraph::deviceName((string)$dev->deviceId);
            $descr = (string)$dev->description;
            $names[$name] = [
                'descr' => sprintf('%s (%s on %s%s)', $name, (string)$dev->mac, $parent, $descr != '' ? ' - ' . $descr : ''),
                'ifdescr' => $descr,
                'name' => $name,
                'exclude' => [$parent],
            ];
        }
    }
    return [[
        'function' => 'wanmux_configure_device',
        'configurable' => true,
        'pattern' => '^' . Netgraph::PREFIX . '[0-9]+$',
        'spoofmac' => false,
        'type' => 'wanmux',
        'volatile' => true,
        'names' => $names,
    ]];
}

/* called by OPNsense right before it configures the interface on $device: create, never restart */
function wanmux_configure_device($device)
{
    $res = Netgraph::apply($device);
    foreach ($res['errors'] as $err) {
        syslog(LOG_ERR, "wanmux: {$err}");
    }
    wanmux_netflow_resync($res['created']);
}

/*
 * A recreated device is a new ifnet with a new ng_ether node, so OPNsense's NetFlow capture on it is
 * gone. Let OPNsense rebuild its own graph when NetFlow runs and captures one of these devices:
 * /usr/local/etc/rc.d/netflow restart (stop + start; what configd "netflow restart" runs, called
 * directly because this may already run inside a configd action). At boot NetFlow starts after the
 * interfaces, so nothing happens there.
 */
function wanmux_netflow_resync($devices)
{
    foreach ($devices as $device) {
        if (Netgraph::netflowWants($device)) {
            syslog(LOG_NOTICE, "wanmux: {$device} recreated, restarting NetFlow capture");
            mwexecf('/usr/local/etc/rc.d/netflow %s', ['restart']);
            return;
        }
    }
}

function wanmux_configure_do($verbose = false)
{
    /* interfaces_restart_by_device() ends in system_routing_configure() and the crontab below needs
     * system_cron_configure(), both in system.inc; the health check (wanmux.php check) runs outside
     * pluginctl, which would otherwise have loaded it (found in the lab, 2026-11-26) */
    require_once('system.inc');
    service_log('Configuring WAN multiplexer devices...', $verbose);
    $res = Netgraph::apply();
    foreach ($res['errors'] as $err) {
        syslog(LOG_ERR, "wanmux: {$err}");
    }
    foreach (['created', 'changed', 'removed'] as $what) {
        if (!empty($res[$what])) {
            syslog(LOG_NOTICE, sprintf('wanmux: %s %s', $what, implode(' ', $res[$what])));
        }
    }
    /* NetFlow first: it needs only the ifnet, and the interface restart below can take a while */
    wanmux_netflow_resync($res['created']);
    /* a recreated device is a new ifnet, a new MAC needs a new DHCP lease: reconfigure the
     * interfaces assigned to them (interfaces_restart_by_device(), interfaces.inc) */
    $restart = array_merge($res['created'], $res['changed']);
    if (!empty($restart)) {
        interfaces_restart_by_device($verbose, $restart);
    }
    /* the health-check cron job exists only while enabled (wanmux_cron()); rewrite the crontab so
     * an enable/disable in the GUI takes effect without a reboot (system_cron_configure(), system.inc) */
    system_cron_configure($verbose);
    service_log("done.\n", $verbose);
}

function wanmux_cron()
{
    $jobs = [];
    if (wanmux_enabled()) {
        $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d wanmux check', '*'];
    }
    return $jobs;
}
