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

use OPNsense\Base\BaseModel;
use OPNsense\Base\Messages\Message;
use OPNsense\Core\Config;

class Wanmux extends BaseModel
{
    public function performValidation($validateFullModel = false)
    {
        $messages = parent::performValidation($validateFullModel);

        $parent = (string)$this->general->parent;
        if ((string)$this->general->enabled == '1' && $parent == '') {
            $messages->appendMessage(new Message(
                gettext('Choose the port the ISP cable is plugged into before enabling.'),
                'general.parent'
            ));
        }
        if ((string)$this->general->enabled == '1' && $parent != '') {
            /* checked on every save while enabled, not only when the port field changes: otherwise
             * ticking Enable with a port chosen earlier and assigned meanwhile passed (lab, 2026.11.26g).
             * The port must not carry an OPNsense interface itself: with the netgraph "lower" hook
             * connected every received frame goes to the bridge, so its own IP config would never
             * receive anything, and a DHCP client on it would burn one of the ISP's leases */
            $cfg = Config::getInstance()->object();
            foreach ($cfg->interfaces->children() as $ifname => $node) {
                if ((string)$node->if == $parent) {
                    $messages->appendMessage(new Message(
                        sprintf(
                            gettext('%s is assigned as interface "%s". Remove that assignment first (Interfaces: Assignments); the virtual interfaces replace it.'),
                            $parent,
                            !empty((string)$node->descr) ? (string)$node->descr : strtoupper($ifname)
                        ),
                        'general.parent'
                    ));
                }
            }
        }

        foreach ($this->devices->device->iterateItems() as $dev) {
            if (!$validateFullModel && !$dev->isFieldChanged()) {
                continue;
            }
            $mac = strtolower((string)$dev->mac);
            if ($mac == '') {
                continue;
            }
            $first = hexdec(substr($mac, 0, 2));
            if ($first & 1) {
                $messages->appendMessage(new Message(
                    gettext('This is a multicast address (lowest bit of the first byte set); an interface needs a unicast MAC, e.g. 02:57:4d:00:00:01.'),
                    $dev->__reference . '.mac'
                ));
            } elseif ($mac == '00:00:00:00:00:00') {
                $messages->appendMessage(new Message(gettext('All-zero MAC is not usable.'), $dev->__reference . '.mac'));
            }
        }
        return $messages;
    }

    /**
     * Random locally administered unicast MAC (first byte xxxxxx10): cannot collide with a
     * vendor-assigned address (IEEE 802 "U/L" bit).
     */
    public static function randomMac()
    {
        $b = [(random_int(0, 255) & 0xfc) | 0x02];
        for ($i = 0; $i < 5; $i++) {
            $b[] = random_int(0, 255);
        }
        return implode(':', array_map(fn($x) => sprintf('%02x', $x), $b));
    }

    public function nextDeviceId()
    {
        $used = [];
        foreach ($this->devices->device->iterateItems() as $dev) {
            $used[] = (int)(string)$dev->deviceId;
        }
        for ($i = 0; $i <= 31; $i++) {
            if (!in_array($i, $used)) {
                return $i;
            }
        }
        return 0;
    }
}
