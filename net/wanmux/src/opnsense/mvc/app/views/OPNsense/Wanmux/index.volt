{#
 # Copyright (C) 2026 os-wanmux contributors
 # SPDX-License-Identifier: GPL-3.0-or-later
 #
 # This program is free software: you can redistribute it and/or modify
 # it under the terms of the GNU General Public License as published by
 # the Free Software Foundation, either version 3 of the License, or
 # (at your option) any later version.
 #
 # This program is distributed in the hope that it will be useful,
 # but WITHOUT ANY WARRANTY; without even the implied warranty of
 # MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 # GNU General Public License for more details.
 #
 # You should have received a copy of the GNU General Public License
 # along with this program.  If not, see <https://www.gnu.org/licenses/>.
 #}

<script>
    $(document).ready(function () {
        mapDataToFormUI({'frm_general': '/api/wanmux/settings/get'}).done(function () {
            formatTokenizersUI();
            $('.selectpicker').selectpicker('refresh');
        });

        $("#{{formGridDevice['table_id']}}").UIBootgrid({
            search: '/api/wanmux/settings/search_device/',
            get: '/api/wanmux/settings/get_device/',
            set: '/api/wanmux/settings/set_device/',
            add: '/api/wanmux/settings/add_device/',
            del: '/api/wanmux/settings/del_device/',
            toggle: '/api/wanmux/settings/toggle_device/',
            options: {
                formatters: {
                    wmxName: function (column, row) {
                        return 'wmx' + $('<div>').text(row[column.id]).html();
                    }
                }
            }
        });

        function yesno(ok, yes, no) {
            return $('<span>').addClass(ok ? 'text-success' : 'text-danger').text(ok ? yes : no);
        }

        function loadStatus() {
            ajaxGet('/api/wanmux/service/status', {}, function (data, status) {
                var $body = $('#wanmux_status tbody').empty();
                var summary = $('#wanmux_summary').empty();
                /* core's ajaxGet also calls back on failure, with the error body or {} and a status
                 * other than "success": say so instead of showing it as "disabled" */
                if (status !== 'success' || !data || data.error || typeof data.enabled === 'undefined') {
                    summary.append(yesno(false, '', "{{ lang._('Could not read the state from the system; see System: Log Files: General (wanmux).') }}"));
                    return;
                }
                if (!data.enabled) {
                    summary.append($('<span>').text("{{ lang._('Disabled: no virtual interfaces are built.') }}"));
                    return;
                }
                summary.append(
                    $('<span>').text("{{ lang._('Port') }} " + (data.parent || '-') + ": "),
                    yesno(data.parent_exists, "{{ lang._('present') }}", "{{ lang._('missing') }}"),
                    $('<span>').text(" · {{ lang._('bridge') }} "),
                    yesno(data.bridge_exists, "{{ lang._('built') }}", "{{ lang._('missing') }}"),
                    $('<span>').text(" · {{ lang._('promiscuous') }} "),
                    yesno(data.promisc === true, "{{ lang._('on') }}", "{{ lang._('off') }}")
                );
                if (!data.healthy) {
                    summary.append($('<br>'), yesno(false, '', "{{ lang._('Not as configured. The health check retries every minute; the reason is in System: Log Files: General (wanmux).') }}"));
                }
                $.each(data.devices || {}, function (name, d) {
                    $body.append($('<tr>').append(
                        $('<td>').text(name),
                        $('<td>').text(d.descr || ''),
                        $('<td>').append(yesno(d.exists, "{{ lang._('yes') }}", "{{ lang._('no') }}")),
                        $('<td>').append(yesno(d.linked, "{{ lang._('yes') }}", "{{ lang._('no') }}")),
                        $('<td>').append(yesno(d.mac_actual === d.mac, d.mac_actual, (d.mac_actual || '-') + ' ≠ ' + d.mac)),
                        $('<td>').text(d.ipv4 || '-')
                    ));
                });
            });
        }
        loadStatus();

        $('#applyAct').click(function () {
            var $btn = $(this);
            $btn.find('.fa-spinner').removeClass('hidden');
            saveFormToEndpoint('/api/wanmux/settings/set', 'frm_general', function () {
                ajaxCall('/api/wanmux/service/reconfigure', {}, function (data, status) {
                    $btn.find('.fa-spinner').addClass('hidden');
                    if (status !== 'success' || !data || data.status !== 'ok') {
                        BootstrapDialog.show({
                            type: BootstrapDialog.TYPE_DANGER,
                            title: "{{ lang._('Apply failed') }}",
                            message: $('<div>').text((data && data.status) ? data.status : "{{ lang._('No answer from the system.') }}").html(),
                            buttons: [{label: "{{ lang._('Close') }}", action: function (d) { d.close(); }}]
                        });
                    }
                    $("#{{formGridDevice['table_id']}}").bootgrid('reload');
                    loadStatus();
                });
            }, true, function () {
                $btn.find('.fa-spinner').addClass('hidden');
            });
        });
    });
</script>

<div class="content-box __mb">
    {{ partial('layout_partials/base_form', ['fields': generalForm, 'id': 'frm_general']) }}
</div>

<div class="content-box __mb">
    <div class="content-box-main">
        <div class="table-responsive" style="padding: 10px 15px 0 15px;">
            <strong>{{ lang._('Virtual WAN interfaces') }}</strong>
            <p class="text-muted">{{ lang._('One row per public address. After Apply, assign each wmx device under Interfaces: Assignments and set it to DHCP like a normal WAN. Most bridge-mode ISPs cap the number of MACs per connection (e.g. 5); an extra device simply gets no lease.') }}</p>
        </div>
    </div>
    {{ partial('layout_partials/base_bootgrid_table', formGridDevice) }}
</div>

<div class="content-box __mb">
    <div class="content-box-main" style="padding: 10px 15px;">
        <button class="btn btn-primary" id="applyAct" type="button"><b>{{ lang._('Apply') }}</b> <i class="fa fa-spinner fa-pulse hidden"></i></button>
        <span class="text-muted" style="margin-left: 1em;">{{ lang._('Saves the settings above, builds or repairs the virtual interfaces, and restarts the WANs on any device that was recreated or got a new MAC (their DHCP clients ask again).') }}</span>
    </div>
</div>

<div class="content-box">
    <div class="content-box-main" style="padding: 10px 15px;">
        <strong>{{ lang._('Live state') }}</strong>
        <p class="text-muted">{{ lang._('What the system has right now, compared with the settings. A health check runs every minute and rebuilds anything missing.') }}</p>
        <p id="wanmux_summary"></p>
        <table class="table table-condensed" id="wanmux_status">
            <thead><tr>
                <th>{{ lang._('Device') }}</th><th>{{ lang._('Description') }}</th><th>{{ lang._('Exists') }}</th>
                <th>{{ lang._('On bridge') }}</th><th>{{ lang._('MAC') }}</th><th>{{ lang._('IPv4') }}</th>
            </tr></thead>
            <tbody></tbody>
        </table>
    </div>
</div>

{{ partial('layout_partials/base_dialog', ['fields': formDialogDevice, 'id': formGridDevice['edit_dialog_id'], 'label': lang._('Edit virtual interface')]) }}
