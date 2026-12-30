<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use AcePortal\Auth;

$u = Auth::requireRoles(['admin']);
$error = null;
$flash = getFlash();
$createValues = [];
$editValues = null;
$editId = 0;

$editIdRaw = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($editIdRaw && $editIdRaw > 0 && (string)($_GET['action'] ?? '') === 'edit') {
    $editId = (int)$editIdRaw;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? 'create');

    try {
        if ($action === 'create') {
            $createValues = $_POST;
            $name = trim((string)($_POST['full_name'] ?? ''));
            $email = mb_strtolower(trim((string)($_POST['staff_account_email'] ?? '')));
            $password = (string)($_POST['staff_temporary_password'] ?? '');
            $confirmPassword = (string)($_POST['staff_confirm_password'] ?? '');

            if ($name === '') throw new RuntimeException('Enter the staff member name.');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid staff email address.');
            if (mb_strlen($password) < 6 || mb_strlen($password) > 12) {
                throw new RuntimeException('Password must be between 6 and 12 characters.');
            }
            if (!hash_equals($password, $confirmPassword)) {
                throw new RuntimeException('Password and confirmation do not match.');
            }

            $insert = db()->prepare(
                "INSERT INTO users(role, full_name, email, password_hash, created_by)
                 VALUES('staff', :name, :email, :password_hash, :actor)"
            );
            $insert->execute([
                'name'=>$name,
                'email'=>$email,
                'password_hash'=>password_hash($password, PASSWORD_DEFAULT),
                'actor'=>(int)$u['id']
            ]);
            $newId = (int)db()->lastInsertId();
            audit('create', 'user', $newId, 'Created staff account');
            flash('success', 'Staff account created successfully.');
            redirect('/agency/staff.php');
        }

        if ($action === 'update') {
            $editId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$editId || $editId < 1) throw new RuntimeException('Select a valid staff account to edit.');

            $editValues = [
                'id'=>(int)$editId,
                'full_name'=>trim((string)($_POST['full_name'] ?? '')),
                'email'=>mb_strtolower(trim((string)($_POST['email'] ?? '')))
            ];
            $password = (string)($_POST['new_password'] ?? '');
            $confirmPassword = (string)($_POST['confirm_password'] ?? '');

            $find = db()->prepare("SELECT id FROM users WHERE id = :id AND role = 'staff' LIMIT 1");
            $find->execute(['id'=>(int)$editId]);
            if (!$find->fetchColumn()) throw new RuntimeException('Staff account not found.');

            if ($editValues['full_name'] === '') throw new RuntimeException('Enter the staff member name.');
            if (!filter_var($editValues['email'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid staff email address.');

            if ($password !== '') {
                if (mb_strlen($password) < 6 || mb_strlen($password) > 12) {
                    throw new RuntimeException('New password must be between 6 and 12 characters.');
                }
                if (!hash_equals($password, $confirmPassword)) {
                    throw new RuntimeException('New password and confirmation do not match.');
                }

                $update = db()->prepare(
                    "UPDATE users
                     SET full_name = :name, email = :email, password_hash = :password_hash
                     WHERE id = :id AND role = 'staff'"
                );
                $update->execute([
                    'name'=>$editValues['full_name'],
                    'email'=>$editValues['email'],
                    'password_hash'=>password_hash($password, PASSWORD_DEFAULT),
                    'id'=>(int)$editId
                ]);
                $auditSummary = 'Updated staff account details and password';
            } else {
                if ($confirmPassword !== '') throw new RuntimeException('Leave both password fields blank or complete both of them.');
                $update = db()->prepare(
                    "UPDATE users SET full_name = :name, email = :email
                     WHERE id = :id AND role = 'staff'"
                );
                $update->execute([
                    'name'=>$editValues['full_name'],
                    'email'=>$editValues['email'],
                    'id'=>(int)$editId
                ]);
                $auditSummary = 'Updated staff account details';
            }

            audit('update', 'user', (int)$editId, $auditSummary);
            flash('success', 'Staff account updated successfully.');
            redirect('/agency/staff.php');
        }

        if ($action === 'delete') {
            $deleteId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$deleteId || $deleteId < 1) throw new RuntimeException('Select a valid staff account to delete.');

            $find = db()->prepare("SELECT full_name FROM users WHERE id = :id AND role = 'staff' LIMIT 1");
            $find->execute(['id'=>(int)$deleteId]);
            $staffName = $find->fetchColumn();
            if ($staffName === false) throw new RuntimeException('Staff account not found.');

            $delete = db()->prepare("DELETE FROM users WHERE id = :id AND role = 'staff'");
            $delete->execute(['id'=>(int)$deleteId]);
            if ($delete->rowCount() !== 1) throw new RuntimeException('Staff account could not be deleted.');

            audit('delete', 'user', (int)$deleteId, 'Deleted staff account '.$staffName);
            flash('success', 'Staff account deleted successfully.');
            redirect('/agency/staff.php');
        }

        throw new RuntimeException('Invalid staff action.');
    } catch (Throwable $exception) {
        if ($exception instanceof PDOException && (string)$exception->getCode() === '23000') {
            $error = 'That email address is already registered, or this staff record is still linked to protected data.';
        } else {
            $error = $exception->getMessage();
        }
        if ($action === 'create') {
            $createValues = $_POST;
        } elseif ($action === 'update') {
            $editId = (int)($_POST['staff_id'] ?? 0);
            $editValues = [
                'id'=>$editId,
                'full_name'=>trim((string)($_POST['full_name'] ?? '')),
                'email'=>mb_strtolower(trim((string)($_POST['email'] ?? '')))
            ];
        }
    }
}

if ($editId > 0 && $editValues === null) {
    $find = db()->prepare("SELECT id, full_name, email FROM users WHERE id = :id AND role = 'staff' LIMIT 1");
    $find->execute(['id'=>$editId]);
    $editValues = $find->fetch() ?: null;
    if (!$editValues) {
        $editId = 0;
        $error = $error ?: 'Staff account not found.';
    }
}

$staffRows = db()->query(
    "SELECT id, full_name, email, is_active, created_at
     FROM users
     WHERE role = 'staff'
     ORDER BY id DESC"
)->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Staff Accounts · ACE Insurance</title>
<link rel="stylesheet" href="<?=e(appUrl('/assets/app.css?v=20261204-9'))?>">
</head>
<body>
<header class="topbar">
  <div><strong>ACE Insurance</strong><span>Agency Portal</span></div>
  <div><?=e($u['full_name'])?> · Admin <a class="btn light small-btn" href="<?=e(appUrl('/agency/change-password.php'))?>">Change Password</a><a class="btn light small-btn" href="<?=e(appUrl('/logout.php'))?>">Logout</a></div>
</header>
<div class="layout">
  <aside class="sidebar">
    <a href="<?=e(appUrl('/agency/index.php'))?>">Dashboard</a>
    <a href="<?=e(appUrl('/agency/finance.php'))?>">Finance Billing Manage</a>
    <a href="<?=e(appUrl('/agency/claims.php'))?>">Claims Management</a>
    
    <a href="<?=e(appUrl('/agency/crud.php?entity=insureds'))?>">Insureds</a>
    <a href="<?=e(appUrl('/agency/crud.php?entity=vehicles'))?>">Vehicles</a>
    <a href="<?=e(appUrl('/agency/crud.php?entity=policies'))?>">Policies</a>
    <a href="<?=e(appUrl('/agency/crud.php?entity=drivers'))?>">Drivers</a>
    <a href="<?=e(appUrl('/agency/endorsements.php'))?>">Endorsements</a>
    <a href="<?=e(appUrl('/agency/own-company.php'))?>">Own Company</a>
    <a class="selected" href="<?=e(appUrl('/agency/staff.php'))?>">Staff Accounts</a>
    <a href="<?=e(appUrl('/agency/audit-logs.php'))?>">Activity Logs</a>
    
  </aside>
  <main class="main staff-main">
    <div class="page-title">
      <div><h1>Staff Accounts</h1><p class="muted">Admins can create, update and remove staff accounts.</p></div>
    </div>
    <?php if($flash):?><div class="alert success"><?=e((string)$flash['message'])?></div><?php endif;?>
    <?php if($error):?><div class="alert error"><?=e($error)?></div><?php endif;?>

    <?php if($editId > 0 && is_array($editValues)):?>
      <section class="panel staff-form-panel">
        <div class="staff-panel-heading"><div><h2>Edit Staff</h2><p>Update the staff member's name or email. Enter a new password only when you want to change it.</p></div></div>
        <form method="post" class="form-grid staff-form" autocomplete="off">
          <input type="hidden" name="_csrf" value="<?=e(csrfToken())?>">
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="staff_id" value="<?=(int)$editId?>">
          <label>Full Name<input name="full_name" maxlength="160" required value="<?=e((string)($editValues['full_name']??''))?>"></label>
          <label>Email Address<input type="email" name="email" maxlength="254" required autocomplete="off" value="<?=e((string)($editValues['email']??''))?>"></label>
          <div class="staff-password-section">
            <h3>Change Password <span>Optional</span></h3>
            <p>Leave both password fields blank to keep the current password.</p>
            <label>New Password<input type="password" name="new_password" minlength="6" maxlength="12" autocomplete="new-password" value="" placeholder="Enter new password"></label>
            <label>Confirm New Password<input type="password" name="confirm_password" minlength="6" maxlength="12" autocomplete="new-password" value="" placeholder="Re-enter new password"></label>
          </div>
          <div class="form-actions">
            <button class="btn primary" type="submit">Save Changes</button>
            <a class="btn light" href="<?=e(appUrl('/agency/staff.php'))?>">Cancel</a>
          </div>
        </form>
      </section>
    <?php else:?>
      <section class="panel staff-form-panel">
        <div class="staff-panel-heading"><div><h2>Create Staff</h2><p>Set up a staff login. Email and password fields start blank for every new account.</p></div></div>
        <form method="post" class="form-grid staff-form" id="create-staff-form" autocomplete="off">
          <input type="hidden" name="_csrf" value="<?=e(csrfToken())?>">
          <input type="hidden" name="action" value="create">
          <label>Full Name<input name="full_name" maxlength="160" required value="<?=e((string)($createValues['full_name']??''))?>"></label>
          <label>Email Address<input type="email" id="staff-create-email" name="staff_account_email" maxlength="254" required value="<?=e((string)($createValues['staff_account_email']??''))?>" autocomplete="off" placeholder="name@example.com"></label>
          <label>Create Password<input type="password" id="staff-create-password" name="staff_temporary_password" minlength="6" maxlength="12" required value="" autocomplete="new-password" placeholder="6 to 12 characters"></label>
          <label>Confirm Password<input type="password" id="staff-create-confirm-password" name="staff_confirm_password" minlength="6" maxlength="12" required value="" autocomplete="new-password" placeholder="Re-enter password"></label>
          <div class="form-actions"><button class="btn primary" type="submit">Create Staff</button></div>
        </form>
      </section>
    <?php endif;?>

    <section class="panel staff-list-panel">
      <div class="staff-panel-heading"><div><h2>Staff Members</h2><p><?=count($staffRows)?> staff account<?=count($staffRows)===1?'':'s'?></p></div></div>
      <div class="table-wrap">
        <table class="staff-table">
          <thead><tr><th>ID</th><th>Name</th><th>Email</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
          <tbody>
          <?php foreach($staffRows as $staffRow):?>
            <tr>
              <td><?=(int)$staffRow['id']?></td>
              <td><strong><?=e((string)$staffRow['full_name'])?></strong></td>
              <td><?=e((string)$staffRow['email'])?></td>
              <td><span class="staff-status-pill <?=$staffRow['is_active']?'is-active':'is-inactive'?>"><?=!empty($staffRow['is_active'])?'Active':'Disabled'?></span></td>
              <td><?=e((string)$staffRow['created_at'])?></td>
              <td><div class="staff-row-actions">
                <a class="btn light small-btn" href="<?=e(appUrl('/agency/staff.php?action=edit&id='.(int)$staffRow['id']))?>">Edit</a>
                <form method="post" onsubmit="return confirm('Permanently delete this staff account? Historical endorsement and activity records will remain, but the staff name will no longer be linked.');">
                  <input type="hidden" name="_csrf" value="<?=e(csrfToken())?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="staff_id" value="<?=(int)$staffRow['id']?>">
                  <button class="btn light small-btn staff-delete-button" type="submit">Delete</button>
                </form>
              </div></td>
            </tr>
          <?php endforeach;?>
          <?php if(!$staffRows):?><tr><td colspan="6" class="muted staff-empty">No staff accounts have been created yet.</td></tr><?php endif;?>
          </tbody>
        </table>
      </div>
    </section>
  </main>
</div>
</body>
</html>
