<?php
require_once "includes/inc_all_admin.php";
 ?>

<div class="card card-dark">
    <div class="card-header py-3">
        <h3 class="card-title"><i class="fas fa-fw fa-fingerprint me-2"></i>Identity Providers</h3>
    </div>
    <div class="card-body">
        <div class="d-flex flex-wrap gap-3 mb-3 pb-3 border-bottom" role="status" aria-label="Sign-in provider status">
            <?php
            $idp_items = [
                ['Microsoft Entra', ($config_azure_client_id ?? '') !== '' && ($config_azure_client_secret ?? '') !== '' ? 'Configured' : 'Not set up', ($config_azure_client_id ?? '') !== '' && ($config_azure_client_secret ?? '') !== ''],
                ['OpenID Connect', !empty($config_oidc_enabled) ? (($config_oidc_issuer ?? '') !== '' && ($config_oidc_client_id ?? '') !== '' ? 'On' : 'On, but issuer or client ID missing') : 'Off', !empty($config_oidc_enabled) && ($config_oidc_issuer ?? '') !== '' && ($config_oidc_client_id ?? '') !== ''],
            ];
            foreach ($idp_items as $idp_item) { ?>
                <span><strong><?= nullable_htmlentities($idp_item[0]) ?></strong> <span class="badge <?= $idp_item[2] ? 'bg-success' : 'bg-secondary' ?>"><?= nullable_htmlentities($idp_item[1]) ?></span></span>
            <?php } ?>
            <a href="#oidc_enabled" class="ms-auto small">Jump to OpenID Connect</a>
        </div>
        <form action="post.php" method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?>">

            <h4>Department Portal SSO via Microsoft Entra</h4>

            <div class="form-group">
                <label>MS Entra OAuth App (Client) ID</label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                    </div>
                    <input type="text" class="form-control" name="azure_client_id" placeholder="e721e3b6-01d6-50e8-7f22-c84d951a52e7" value="<?php echo nullable_htmlentities($config_azure_client_id); ?>">
                </div>
            </div>

            <div class="form-group">
                <label>MS Entra OAuth Secret</label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-key"></i></span>
                    </div>
                    <input type="password" class="form-control" name="azure_client_secret" placeholder="<?= $config_azure_client_secret !== '' ? 'Saved — leave blank to keep' : 'Client secret' ?>" autocomplete="new-password">
                </div>
            </div>

            <hr>

            <button type="submit" name="edit_identity_provider" class="btn btn-primary text-bold"><i class="fa fa-check me-2"></i>Save</button>

        </form>

        <hr class="my-4">
        <form action="post.php" method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <h4>OpenID Connect for Department Portal</h4>
            <p class="text-muted">Connect Authentik, Keycloak, or Ory Hydra. Register <code>https://<?= nullable_htmlentities($config_base_url) ?>/client/login_oidc.php</code> as the exact redirect URI. Link each Department login to its provider subject in Administration &gt; Users &gt; Department logins (or leave the subject blank and use first sign-in linking below).</p>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="oidc_enabled" name="oidc_enabled" value="1" <?= $config_oidc_enabled ? 'checked' : '' ?>>
                <label class="form-check-label" for="oidc_enabled">Enable company SSO sign-in</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="oidc_link_by_email" name="oidc_link_by_email" value="1" <?= $config_oidc_link_by_email ? 'checked' : '' ?>>
                <label class="form-check-label" for="oidc_link_by_email">Link logins on first sign-in by email</label>
                <small class="form-text text-muted d-block">Optional. For a Department login set to OpenID Connect with the subject left blank, the first sign-in is linked to the provider account when the email matches exactly. After that only the provider's subject is used, so later email changes never matter.</small>
            </div>
            <div class="form-check mb-3 ms-4">
                <input class="form-check-input" type="checkbox" id="oidc_require_verified_email" name="oidc_require_verified_email" value="1" <?= $config_oidc_require_verified_email ? 'checked' : '' ?>>
                <label class="form-check-label" for="oidc_require_verified_email">Require the provider to confirm the email is verified</label>
                <small class="form-text text-muted d-block">Recommended. Turn this off only if your provider does not send a verified flag (Authentik sends false by default) and only administrators can create users or change email addresses there. With it off, anyone who can set their provider email to a blank login's email can claim that login on first sign-in.</small>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="oidc_agent_enabled" name="oidc_agent_enabled" value="1" <?= $config_oidc_agent_enabled ? 'checked' : '' ?>>
                <label class="form-check-label" for="oidc_agent_enabled">Let agents sign in with company SSO</label>
                <small class="form-text text-muted d-block">Optional. Adds a company SSO button to the agent sign-in page. An agent can use it only after you link them to their provider subject in Administration &gt; Users. Administrators always keep local sign-in and cannot use it. An agent's own two-factor code is still asked for after SSO, and the credential vault stays locked until they sign in with their password or a passkey.</small>
            </div>
            <div class="form-group">
                <label for="oidc_issuer">Issuer URL</label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-globe"></i></span>
                    </div>
                    <input class="form-control" type="url" id="oidc_issuer" name="oidc_issuer" value="<?= nullable_htmlentities($config_oidc_issuer) ?>" placeholder="https://login.example.org/application/o/rivetit" maxlength="255">
                </div>
                <small class="form-text text-muted">Use the exact issuer from the provider's OpenID discovery document. HTTPS is required.</small>
            </div>
            <div class="form-group">
                <label for="oidc_private_hosts_allow">Internal identity provider hosts (optional)</label>
                <input class="form-control" id="oidc_private_hosts_allow" name="oidc_private_hosts_allow" maxlength="500" value="<?= nullable_htmlentities(\ITFlow\Platform\PlatformSettings::get($mysqli, 'oidc_private_hosts_allow', '')) ?>" placeholder="sso.corp.example">
                <small class="form-text text-muted">By default RivetIT only contacts an identity provider on a public internet address. If yours runs on an internal address, list its exact host name here (comma separated). Anything not listed that resolves to a private, loopback, link-local or cloud-metadata address is refused.</small>
            </div>
            <div class="form-group">
                <label for="oidc_client_id">Client ID</label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                    </div>
                    <input class="form-control" id="oidc_client_id" name="oidc_client_id" value="<?= nullable_htmlentities($config_oidc_client_id) ?>" maxlength="255">
                </div>
            </div>
            <div class="form-group">
                <label for="oidc_client_secret">Client secret</label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-key"></i></span>
                    </div>
                    <input class="form-control" type="password" id="oidc_client_secret" name="oidc_client_secret" autocomplete="new-password" placeholder="<?= $config_oidc_secret_saved ? 'Saved — leave blank to keep' : 'Client secret' ?>">
                </div>
            </div>
            <button type="submit" name="edit_oidc_provider" class="btn btn-primary"><i class="fa fa-check me-2"></i>Save OpenID Connect</button>
        </form>
    </div>
</div>

<?php require_once "../includes/footer.php";
