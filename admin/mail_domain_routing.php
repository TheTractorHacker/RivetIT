<?php
declare(strict_types=1);

/**
 * Admin > Ticketing > Mail domain routing (IT-DS-27).
 * The email parser files mail from an unknown sender at a department's domain straight into that department only for the department +
 * domain pairs listed here. Anything else waits in the unknown-sender review queue.
 */
require_once "includes/inc_all_admin.php";
enforceAdminPermission();
require_once "../includes/mail_routing_guard.php";

$routing_rows = mysqli_query($mysqli, "SELECT r.routing_id, r.routing_domain, r.routing_created_at, c.client_id, c.client_name, u.user_name
    FROM mail_domain_routing r
    LEFT JOIN clients c ON c.client_id = r.routing_client_id
    LEFT JOIN users u ON u.user_id = r.routing_created_by
    ORDER BY c.client_name, r.routing_domain");
$routing_clients = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name");
?>

<div class="card">
    <div class="card-header py-3">
        <h3 class="card-title"><i class="fas fa-fw fa-route me-2"></i>Mail domain routing</h3>
    </div>
    <div class="card-body">
        <p class="text-muted">Mail from a sender the system does not know yet is normally held for review. For each department and domain listed here, mail from an unknown sender at that domain is filed straight into that department (a contact and a ticket are created). A domain a technician merely recorded on a department is never enough. Public mail providers (gmail.com, outlook.com, and similar) cannot be added.</p>

        <form action="post.php" method="post" class="row g-2 align-items-end mb-4">
            <input type="hidden" name="csrf_token" value="<?= nullable_htmlentities($_SESSION['csrf_token']) ?>">
            <div class="col-md-4">
                <label for="routing_client_id" class="form-label">Department</label>
                <select class="form-select" id="routing_client_id" name="routing_client_id" required>
                    <option value="">Choose...</option>
                    <?php while ($rc = mysqli_fetch_assoc($routing_clients)) { ?>
                        <option value="<?= intval($rc['client_id']) ?>"><?= nullable_htmlentities($rc['client_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-md-4">
                <label for="routing_domain" class="form-label">Domain</label>
                <input type="text" class="form-control" id="routing_domain" name="routing_domain" placeholder="example.com" maxlength="190" required>
            </div>
            <div class="col-md-2">
                <button type="submit" name="add_mail_domain_routing" class="btn btn-primary"><i class="fas fa-plus me-1"></i>Allow</button>
            </div>
        </form>

        <div class="table-responsive">
            <table class="table table-sm">
                <thead><tr><th>Department</th><th>Domain</th><th>Added</th><th>By</th><th class="text-end">Action</th></tr></thead>
                <tbody>
                <?php $routing_n = 0; while ($rr = mysqli_fetch_assoc($routing_rows)) { $routing_n++; ?>
                    <tr>
                        <td><?= nullable_htmlentities($rr['client_name'] ?? '(deleted department #' . intval($rr['client_id']) . ')') ?></td>
                        <td><code><?= nullable_htmlentities($rr['routing_domain']) ?></code></td>
                        <td><?= nullable_htmlentities($rr['routing_created_at']) ?></td>
                        <td><?= nullable_htmlentities($rr['user_name'] ?? '') ?></td>
                        <td class="text-end">
                            <form action="post.php" method="post" class="d-inline" onsubmit="return confirm('Stop filing mail from this domain into this department?');">
                                <input type="hidden" name="csrf_token" value="<?= nullable_htmlentities($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="routing_id" value="<?= intval($rr['routing_id']) ?>">
                                <button type="submit" name="remove_mail_domain_routing" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash me-1"></i>Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php } if ($routing_n === 0) { ?>
                    <tr><td colspan="5" class="text-muted">No domains allowed. All unknown senders go to the review queue.</td></tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php
require_once "../includes/footer.php";
