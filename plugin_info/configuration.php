<?php
require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
?>
<form class="form-horizontal">
    <fieldset>
        <div class="form-group">
            <label class="col-sm-3 control-label">{{Identifiant Cozytouch (Email)}}</label>
            <div class="col-sm-4">
                <input class="configKey form-control" data-l1key="username" type="text" />
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label">{{Mot de passe Cozytouch}}</label>
            <div class="col-sm-4">
                <input class="configKey form-control" data-l1key="password" type="password" />
            </div>
        </div>
    </fieldset>
</form>