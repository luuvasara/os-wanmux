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

namespace OPNsense\Wanmux\Api;

use OPNsense\Base\ApiMutableModelControllerBase;

class SettingsController extends ApiMutableModelControllerBase
{
    protected static $internalModelName = 'wanmux';
    protected static $internalModelClass = '\OPNsense\Wanmux\Wanmux';

    public function searchDeviceAction()
    {
        return $this->searchBase('devices.device', ['enabled', 'deviceId', 'mac', 'description'], 'deviceId');
    }

    public function getDeviceAction($uuid = null)
    {
        $result = $this->getBase('device', 'devices.device', $uuid);
        if ($uuid == null && isset($result['device'])) {
            /* a new row: offer the next free number and a fresh locally administered MAC */
            $mdl = $this->getModel();
            $result['device']['deviceId'] = (string)$mdl->nextDeviceId();
            $result['device']['mac'] = \OPNsense\Wanmux\Wanmux::randomMac();
        }
        return $result;
    }

    public function addDeviceAction()
    {
        return $this->addBase('device', 'devices.device');
    }

    public function setDeviceAction($uuid)
    {
        return $this->setBase('device', 'devices.device', $uuid);
    }

    public function delDeviceAction($uuid)
    {
        return $this->delBase('devices.device', $uuid);
    }

    public function toggleDeviceAction($uuid, $enabled = null)
    {
        return $this->toggleBase('devices.device', $uuid, $enabled);
    }
}
