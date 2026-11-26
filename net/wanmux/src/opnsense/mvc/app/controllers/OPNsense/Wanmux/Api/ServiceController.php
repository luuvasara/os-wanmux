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

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;

class ServiceController extends ApiControllerBase
{
    /**
     * build/repair the netgraph nodes and reconfigure interfaces whose device changed
     */
    public function reconfigureAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $out = trim((new Backend())->configdRun('wanmux reconfigure'));
        return ['status' => strtolower($out) == 'ok' || $out == '' ? 'ok' : $out];
    }

    /**
     * what exists against what is configured (read-only)
     */
    public function statusAction()
    {
        $data = json_decode((new Backend())->configdRun('wanmux status'), true);
        return is_array($data) ? $data : ['healthy' => false, 'error' => 'no status from backend'];
    }
}
