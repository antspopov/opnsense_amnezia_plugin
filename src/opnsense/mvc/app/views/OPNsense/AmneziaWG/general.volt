{#
 # Copyright (c) 2024 AmneziaWG Plugin
 # All rights reserved.
 #}

<script>
    $( document ).ready(function() {
        // Load general settings directly
        ajaxGet("/api/amneziawg/general/get", {}, function(data, status){
            if (data.general && data.general.enabled !== undefined) {
                $("#enabled").prop('checked', data.general.enabled == '1');
            }
        });

        $("#{{formGridInstance['table_id']}}").UIBootgrid({
            search: '/api/amneziawg/instance/search_instance',
            get: '/api/amneziawg/instance/get_instance/',
            set: '/api/amneziawg/instance/set_instance/',
            add: '/api/amneziawg/instance/add_instance/',
            del: '/api/amneziawg/instance/del_instance/',
            toggle: '/api/amneziawg/instance/toggle_instance/'
        });

        $("#reconfigureAct").SimpleActionButton({
            onPreAction: function() {
                const dfObj = new $.Deferred();
                saveFormToEndpoint("/api/amneziawg/general/set", 'frm_general_settings', function(){
                    dfObj.resolve();
                });
                return dfObj;
            }
        });

        /**
         * Move keypair generation button inside the instance form and hook api event
         */
        $("#control_label_instance\\.private_key").append($("#keygen_div").detach().show());
        $("#keygen").click(function(){
            ajaxGet("/api/amneziawg/instance/key_pair", {}, function(data, status){
                if (data.status && data.status === 'ok') {
                    $("#instance\\.private_key").val(data.privkey);
                }
            });
        });

        // update history on tab state and implement navigation
        if(window.location.hash != "") {
            $('a[href="' + window.location.hash + '"]').click()
        }
        $('.nav-tabs a').on('shown.bs.tab', function (e) {
            history.pushState(null, null, e.target.hash);
        });
        $(window).on('hashchange', function(e) {
            $('a[href="' + window.location.hash + '"]').click()
        });
    });
</script>

<!-- Navigation bar -->
<ul class="nav nav-tabs" data-tabs="tabs" id="maintabs">
    <li class="active"><a data-toggle="tab" id="tab_instances" href="#instances">{{ lang._('Instances') }}</a></li>
</ul>

<div class="tab-content content-box tab-content">
    <div id="instances" class="tab-pane fade in active">
        <span id="keygen_div" style="display:none" class="pull-right">
            <button id="keygen" type="button" class="btn btn-secondary" title="{{ lang._('Generate new keypair.') }}" data-toggle="tooltip">
              <i class="fa fa-fw fa-gear"></i>
            </button>
        </span>
        {{ partial('layout_partials/base_bootgrid_table', formGridInstance)}}
    </div>
    {{ partial("layout_partials/base_form",['fields':generalForm,'id':'frm_general_settings'])}}
</div>
{{ partial('layout_partials/base_apply_button', {'data_endpoint': '/api/amneziawg/service/reconfigure'}) }}
{{ partial("layout_partials/base_dialog",['fields':formDialogEditInstance,'id':formGridInstance['edit_dialog_id'],'label':lang._('Edit instance')])}} 