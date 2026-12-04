<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/bootstrap.php';

use AcePortal\Auth;
use AcePortal\CoverageSelection;
use AcePortal\Crud;

$u = Auth::requireRoles(['admin', 'staff']);
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(400); exit('Invalid insured customer ID.'); }

$q = db()->prepare('SELECT * FROM insureds WHERE id = :id LIMIT 1');
$q->execute(['id' => (int)$id]);
$customer = $q->fetch();
if (!$customer) { http_response_code(404); exit('Insured customer not found.'); }

$actionError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $postAction = (string)($_POST['action'] ?? '');
    $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT);
    $entity = match ($postAction) {
        'delete_vehicle' => 'vehicles',
        'delete_driver' => 'drivers',
        default => ''
    };
    try {
        if ($entity === '' || !$recordId || $recordId < 1) {
            throw new InvalidArgumentException('Invalid record or action.');
        }
        $recordQuery = db()->prepare("SELECT id FROM {$entity} WHERE id = :id AND insured_id = :insured_id LIMIT 1");
        $recordQuery->execute(['id' => (int)$recordId, 'insured_id' => (int)$id]);
        if (!$recordQuery->fetch()) {
            throw new InvalidArgumentException('This record does not belong to the selected insured customer.');
        }
        Crud::delete($entity, (int)$recordId);
        flash('success', ucfirst($entity === 'vehicles' ? 'Vehicle' : 'Driver') . ' deleted successfully.');
        redirect('/agency/insured-view.php?id=' . (int)$id);
    } catch (Throwable $exception) {
        if ($exception instanceof PDOException && (int)($exception->errorInfo[1] ?? 0) === 1451) {
            $actionError = 'This ' . ($entity === 'vehicles' ? 'vehicle' : 'driver') . ' is linked to one or more policies and cannot be permanently deleted. Remove its policy association first.';
        } elseif ($exception instanceof InvalidArgumentException) {
            $actionError = $exception->getMessage();
        } else {
            error_log('Insured detail record delete failed: ' . $exception->getMessage());
            $actionError = 'The record could not be deleted. Please try again or contact the administrator.';
        }
    }
}
$flash = getFlash();

$q = db()->prepare('SELECT * FROM vehicles WHERE insured_id = :insured_id ORDER BY status DESC, id DESC');
$q->execute(['insured_id' => (int)$id]); $vehicles = $q->fetchAll();
$q = db()->prepare('SELECT * FROM drivers WHERE insured_id = :insured_id ORDER BY status DESC, full_name ASC');
$q->execute(['insured_id' => (int)$id]); $drivers = $q->fetchAll();
$q = db()->prepare('SELECT * FROM policies WHERE insured_id = :insured_id ORDER BY CASE WHEN status = "active" THEN 0 ELSE 1 END, id DESC');
$q->execute(['insured_id' => (int)$id]); $policies = $q->fetchAll();

$vehicleLinks = db()->prepare('SELECT v.* FROM policy_vehicles pv INNER JOIN vehicles v ON v.id = pv.vehicle_id WHERE pv.policy_id = :policy_id AND v.insured_id = :insured_id ORDER BY v.id DESC');
$driverLinks = db()->prepare('SELECT d.* FROM policy_drivers pd INNER JOIN drivers d ON d.id = pd.driver_id WHERE pd.policy_id = :policy_id AND d.insured_id = :insured_id ORDER BY d.full_name ASC');
foreach ($policies as &$policy) {
    $vehicleLinks->execute(['policy_id' => (int)$policy['id'], 'insured_id' => (int)$id]);
    $policy['linked_vehicles'] = $vehicleLinks->fetchAll();
    $driverLinks->execute(['policy_id' => (int)$policy['id'], 'insured_id' => (int)$id]);
    $policy['linked_drivers'] = $driverLinks->fetchAll();
    $decoded = json_decode((string)($policy['coverage_data'] ?? ''), true);
    $policy['coverage_details'] = is_array($decoded) ? $decoded : [];
}
unset($policy);

$money = static fn($value): string => $value === null || $value === '' || !is_numeric($value) ? '—' : '$' . number_format((float)$value, 2, '.', ',');
$date = static function ($value): string { if ($value === null || $value === '') return '—'; $time = strtotime((string)$value); return $time === false ? (string)$value : date('M j, Y', $time); };
$display = static function ($value): string { if ($value === null || $value === '') return '—'; if (is_bool($value)) return $value ? 'Yes' : 'No'; return is_scalar($value) ? (string)$value : '—'; };
$label = static fn(string $key): string => ucwords(str_replace('_', ' ', $key));
$coverageLabelMap = [
 'commercial_general_liability'=>'Commercial General Liability','automobile_liability'=>'Automobile Liability',
 'physical_damage'=>'Physical Damage','motor_truck_cargo'=>'Motor Truck Cargo','umbrella_liability'=>'Umbrella Liability',
 'excess_liability'=>'Excess Liability','workers_compensation_employers_liability'=>"Workers Compensation & Employers' Liability"
];
$coverageOptionLabelMap = [
 'claims_made'=>'Claims-Made','occur'=>'Occur','aggregate_policy'=>'Policy','aggregate_project'=>'Project',
 'aggregate_location'=>'Location','any_auto'=>'Any Auto','all_owned_autos'=>'All Owned Autos',
 'hired_autos'=>'Hired Autos','scheduled_autos'=>'Scheduled Autos','non_owned_autos'=>'Non-Owned Autos',
 'deductible'=>'Deductible','retention'=>'Retention','per_statute'=>'Per Statute','other'=>'Other'
];
$renderTree = function ($data) use (&$renderTree, $label, $display, $coverageLabelMap, $coverageOptionLabelMap): string {
    if (!is_array($data) || !$data) return '<p class="insured-detail-tree-empty">No additional coverage details.</p>';

    // JSON list values (such as insurance_types and selected coverage options) are
    // rendered as readable chips instead of exposing their numeric array indexes.
    if (array_is_list($data)) {
        $html = '<div class="insured-detail-tree-chips">';
        foreach ($data as $value) {
            if (is_array($value)) {
                $html .= '<div class="insured-detail-tree-list-item">' . $renderTree($value) . '</div>';
                continue;
            }
            $raw = (string)$value;
            $caption = $coverageLabelMap[$raw] ?? $coverageOptionLabelMap[$raw] ?? $label($raw);
            $html .= '<span>' . e($caption) . '</span>';
        }
        return $html . '</div>';
    }

    $html = '<div class="insured-detail-tree">';
    foreach ($data as $key => $value) {
        $rawKey = (string)$key;
        $caption = $coverageLabelMap[$rawKey] ?? $coverageOptionLabelMap[$rawKey] ?? $label($rawKey);
        if (is_array($value)) {
            if ($value) {
                $html .= '<section class="insured-detail-tree-group"><strong>' . e($caption) . '</strong>' . $renderTree($value) . '</section>';
            }
        } else {
            $html .= '<div class="insured-detail-tree-item"><span>' . e($caption) . '</span><strong>' . e($display($value)) . '</strong></div>';
        }
    }
    return $html . '</div>';
};
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e((string)$customer['legal_name'])?> · Insured Details</title><link rel="stylesheet" href="<?=e(appUrl('/assets/app.css?v=20261204-5'))?>"></head>
<body class="insured-detail-page">
<header class="topbar"><div><strong>ACE Insurance</strong><span>Agency Portal</span></div><div><?=e($u['full_name'])?> · <?=e($u['role'])?> <a class="btn light small-btn" href="<?=e(appUrl('/agency/change-password.php'))?>">Change Password</a><a class="btn light small-btn" href="<?=e(appUrl('/logout.php'))?>">Logout</a></div></header>
<div class="layout">
<aside class="sidebar">
<a href="<?=e(appUrl('/agency/index.php'))?>">Dashboard</a><a href="<?=e(appUrl('/agency/finance.php'))?>">Finance Billing Manage</a><a href="<?=e(appUrl('/agency/claims.php'))?>">Claims Management</a><a href="<?=e(appUrl('/agency/endorsements.php'))?>">Endorsements</a>
<?php foreach(['insureds'=>'Insured Customers','vehicles'=>'Vehicles','policies'=>'Policies','drivers'=>'Drivers'] as $key=>$module):?><a class="<?=$key==='insureds'?'selected':''?>" href="<?=e(appUrl('/agency/crud.php?entity='.$key))?>"><?=e($module)?></a><?php endforeach;?>
<?php if($u['role']==='admin'):?><a href="<?=e(appUrl('/agency/own-company.php'))?>">Own Company</a><a href="<?=e(appUrl('/agency/staff.php'))?>">Staff Accounts</a><a href="<?=e(appUrl('/agency/audit-logs.php'))?>">Activity Logs</a><?php endif;?>
</aside>
<main class="main insured-detail-main">
<?php if($flash):?><div class="alert <?=e((string)$flash['type'])?>"><?=e((string)$flash['message'])?></div><?php endif;?>
<?php if($actionError):?><div class="alert error"><?=e($actionError)?></div><?php endif;?>
<div class="page-title"><div><h1>Insured Customer Details</h1><p class="muted">Complete customer profile and all associated records.</p></div><div class="insured-detail-page-actions"><a class="btn light" href="<?=e(appUrl('/agency/crud.php?entity=insureds'))?>">← Back to Customers</a><a class="btn primary" href="<?=e(appUrl('/agency/crud.php?entity=insureds&action=edit&id='.(int)$id))?>">Edit Customer</a></div></div>
<section class="panel insured-detail-hero"><div><span class="insured-detail-eyebrow">INSURED PROFILE · #<?=(int)$customer['id']?></span><h2><?=e((string)$customer['legal_name'])?></h2><p><?=e((string)($customer['dba_name'] ?: 'No DBA name'))?> <span>·</span> DOT <?=e((string)$customer['dot_number'])?></p></div><span class="insured-detail-status status-pill <?=$customer['status']==='active'?'is-active':'is-inactive'?>"><?=e(ucfirst((string)$customer['status']))?></span></section>
<div class="insured-detail-stats">
<div class="insured-detail-stat"><span>Vehicles</span><strong><?=count($vehicles)?></strong><small><?=count(array_filter($vehicles,static fn($v)=>($v['status']??'')==='active'))?> active</small></div>
<div class="insured-detail-stat"><span>Drivers</span><strong><?=count($drivers)?></strong><small><?=count(array_filter($drivers,static fn($d)=>($d['status']??'')==='active'))?> active</small></div>
<div class="insured-detail-stat"><span>Policies</span><strong><?=count($policies)?></strong><small><?=count(array_filter($policies,static fn($p)=>($p['status']??'')==='active'))?> active</small></div>
</div>
<section class="panel insured-detail-section">
<div class="insured-detail-section-heading"><div><span class="insured-detail-eyebrow">CUSTOMER</span><h2>Insured Information</h2></div></div>
<div class="insured-detail-info-grid">
<?php foreach(['Legal Name'=>'legal_name','DBA Name'=>'dba_name','DOT Number'=>'dot_number','Email Address'=>'email','Phone Number'=>'phone','Address Line 1'=>'address_line1','Address Line 2'=>'address_line2','City'=>'city','State'=>'state','ZIP / Postal Code'=>'postal_code','Country'=>'country','Account Status'=>'status','Notes'=>'notes','Created At'=>'created_at','Last Updated'=>'updated_at'] as $fieldLabel=>$field):?>
<div class="insured-detail-info-item"><span><?=e($fieldLabel)?></span><strong><?=e($display($customer[$field]??null))?></strong></div>
<?php endforeach;?>
</div></section>
<section class="panel insured-detail-section">
<div class="insured-detail-section-heading"><div><span class="insured-detail-eyebrow">FLEET</span><h2>Vehicles</h2></div><div class="insured-detail-section-actions"><span class="count-pill"><?=count($vehicles)?> total</span><a class="btn primary small-btn" href="<?=e(appUrl('/agency/crud.php?entity=vehicles&action=add&insured_id='.(int)$id))?>">+ Add Vehicle</a></div></div>
<?php if($vehicles):?><div class="table-wrap insured-detail-table-wrap"><table class="insured-detail-table has-sticky-actions"><thead><tr><th>VIN</th><th>Unit</th><th>Vehicle</th><th>Type</th><th>Year</th><th>Value</th><th>Coverages</th><th>Status</th><th class="sticky-action-column">Actions</th></tr></thead><tbody>
<?php foreach($vehicles as $vehicle):$vehicleCoverages=CoverageSelection::labels($vehicle['coverage_selections']??[]);?>
<tr><td class="mono"><?=e((string)$vehicle['vin'])?></td><td><?=e((string)($vehicle['unit_number']?:'—'))?></td><td><strong><?=e(trim((string)($vehicle['make']??'').' '.(string)($vehicle['model']??'')) ?: '—')?></strong></td><td><?=e((string)($vehicle['vehicle_type']?:'—'))?></td><td><?=e((string)($vehicle['model_year']?:'—'))?></td><td><?=$money($vehicle['value_amount']??null)?></td><td><?php if($vehicleCoverages):?><div class="insured-detail-tags"><?php foreach($vehicleCoverages as $coverage):?><span><?=e($coverage)?></span><?php endforeach;?></div><?php else:?>—<?php endif;?></td><td><span class="status-pill <?=$vehicle['status']==='active'?'is-active':'is-inactive'?>"><?=e(ucfirst((string)$vehicle['status']))?></span></td><td class="sticky-action-column"><div class="insured-detail-row-actions"><a class="btn light small-btn" href="<?=e(appUrl('/agency/crud.php?entity=vehicles&action=edit&id='.(int)$vehicle['id']))?>">Edit</a><form method="post" onsubmit="return confirm('Permanently delete this vehicle?')"><input type="hidden" name="_csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="delete_vehicle"><input type="hidden" name="record_id" value="<?=(int)$vehicle['id']?>"><button class="btn light small-btn insured-detail-delete" type="submit">Delete</button></form></div></td></tr>
<?php endforeach;?></tbody></table></div><?php else:?><p class="insured-detail-empty">No vehicles are registered for this customer.</p><?php endif;?>
</section>
<section class="panel insured-detail-section">
<div class="insured-detail-section-heading"><div><span class="insured-detail-eyebrow">PEOPLE</span><h2>Drivers</h2></div><div class="insured-detail-section-actions"><span class="count-pill"><?=count($drivers)?> total</span><a class="btn primary small-btn" href="<?=e(appUrl('/agency/crud.php?entity=drivers&action=add&insured_id='.(int)$id))?>">+ Add Driver</a></div></div>
<?php if($drivers):?><div class="table-wrap insured-detail-table-wrap"><table class="insured-detail-table has-sticky-actions"><thead><tr><th>Driver Name</th><th>License Number</th><th>License State</th><th>Date of Birth</th><th>Excluded</th><th>Coverages</th><th>Status</th><th class="sticky-action-column">Actions</th></tr></thead><tbody>
<?php foreach($drivers as $driver):$driverCoverages=CoverageSelection::labels($driver['coverage_selections']??[]);?>
<tr><td><strong><?=e((string)$driver['full_name'])?></strong></td><td><?=e((string)($driver['license_number']?:'—'))?></td><td><?=e((string)($driver['license_state']?:'—'))?></td><td><?=e($date($driver['date_of_birth']??null))?></td><td><?=!empty($driver['is_excluded'])?'Yes':'No'?></td><td><?php if($driverCoverages):?><div class="insured-detail-tags"><?php foreach($driverCoverages as $coverage):?><span><?=e($coverage)?></span><?php endforeach;?></div><?php else:?>—<?php endif;?></td><td><span class="status-pill <?=$driver['status']==='active'?'is-active':'is-inactive'?>"><?=e(ucfirst((string)$driver['status']))?></span></td><td class="sticky-action-column"><div class="insured-detail-row-actions"><a class="btn light small-btn" href="<?=e(appUrl('/agency/crud.php?entity=drivers&action=edit&id='.(int)$driver['id']))?>">Edit</a><form method="post" onsubmit="return confirm('Permanently delete this driver?')"><input type="hidden" name="_csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="delete_driver"><input type="hidden" name="record_id" value="<?=(int)$driver['id']?>"><button class="btn light small-btn insured-detail-delete" type="submit">Delete</button></form></div></td></tr>
<?php endforeach;?></tbody></table></div><?php else:?><p class="insured-detail-empty">No drivers are registered for this customer.</p><?php endif;?>
</section>
<section class="insured-detail-section insured-detail-policies-section">
<div class="insured-detail-section-heading"><div><span class="insured-detail-eyebrow">INSURANCE</span><h2>Policies</h2></div><span class="count-pill"><?=count($policies)?> total</span></div>
<?php if($policies):foreach($policies as $policy):$policyCoverages=$policy['coverage_details'];$selectedTypes=is_array($policyCoverages['insurance_types']??null)?$policyCoverages['insurance_types']:[];?>
<article class="panel insured-detail-policy-card">
<header class="insured-detail-policy-header"><div><span class="insured-detail-eyebrow">POLICY #<?=(int)$policy['id']?></span><h3><?=e((string)$policy['policy_number'])?></h3><p><?=e((string)($policy['business_line']?:'Insurance Policy'))?></p></div><div class="insured-detail-policy-actions"><span class="status-pill <?=strtolower((string)$policy['status'])==='active'?'is-active':'is-inactive'?>"><?=e(ucfirst((string)$policy['status']))?></span><a class="btn light small-btn" href="<?=e(appUrl('/agency/crud.php?entity=policies&action=edit&id='.(int)$policy['id']))?>">Edit Policy</a></div></header>
<div class="insured-detail-info-grid insured-detail-policy-grid">
<?php foreach(['Insurer A'=>'insurer_a_name','Insurer A NAIC'=>'insurer_a_naic','Insurer B'=>'insurer_b_name','Insurer B NAIC'=>'insurer_b_naic','Insurer C'=>'insurer_c_name','Insurer C NAIC'=>'insurer_c_naic','Insurer D'=>'insurer_d_name','Insurer D NAIC'=>'insurer_d_naic','Insurer E'=>'insurer_e_name','Insurer E NAIC'=>'insurer_e_naic','Insurer F'=>'insurer_f_name','Insurer F NAIC'=>'insurer_f_naic','Broker Name'=>'broker_name','Finance Company'=>'finance_company','Effective Date'=>'effective_date','Expiration Date'=>'expiration_date','Written Premium'=>'written_premium','Estimated Fee'=>'estimated_fee','Estimated Tax'=>'estimated_tax','Total Premium'=>'total_premium','Certificate Number'=>'certificate_number','Revision Number'=>'revision_number','Carrier (Legacy)'=>'carrier_name','Notes'=>'notes'] as $fieldLabel=>$field):?>
<div class="insured-detail-info-item"><span><?=e($fieldLabel)?></span><strong><?php if(in_array($field,['effective_date','expiration_date'],true)):?><?=e($date($policy[$field]??null))?><?php elseif(in_array($field,['written_premium','estimated_fee','estimated_tax','total_premium'],true)):?><?=$money($policy[$field]??null)?><?php else:?><?=e($display($policy[$field]??null))?><?php endif;?></strong></div>
<?php endforeach;?>
</div>
<div class="insured-detail-subsection"><div class="insured-detail-section-heading"><h4>Policy Coverages</h4></div>
<?php if($selectedTypes):?><div class="insured-detail-tags"><?php foreach($selectedTypes as $type):?><span><?=e($coverageLabelMap[$type]??ucwords(str_replace('_',' ',(string)$type)))?></span><?php endforeach;?></div><?php else:?><p class="insured-detail-empty">No coverage types have been selected for this policy.</p><?php endif;?>
<?php if($policyCoverages):?><details class="insured-detail-coverage-details"><summary>View all coverage options, limits and saved coverage details</summary><?=$renderTree($policyCoverages)?></details><?php endif;?>
</div>
<div class="insured-detail-related-grid">
<div class="insured-detail-subsection"><div class="insured-detail-section-heading"><h4>Vehicles on this Policy</h4><span class="count-pill"><?=count($policy['linked_vehicles'])?></span></div>
<?php if($policy['linked_vehicles']):?><ul class="insured-detail-related-list"><?php foreach($policy['linked_vehicles'] as $vehicle):?><li><strong><?=e((string)$vehicle['vin'])?></strong><span><?=e(trim((string)($vehicle['model_year']??'').' '.(string)($vehicle['make']??'').' '.(string)($vehicle['model']??'')))?></span></li><?php endforeach;?></ul><?php else:?><p class="insured-detail-empty">No vehicles are linked to this policy.</p><?php endif;?>
</div>
<div class="insured-detail-subsection"><div class="insured-detail-section-heading"><h4>Drivers on this Policy</h4><span class="count-pill"><?=count($policy['linked_drivers'])?></span></div>
<?php if($policy['linked_drivers']):?><ul class="insured-detail-related-list"><?php foreach($policy['linked_drivers'] as $driver):?><li><strong><?=e((string)$driver['full_name'])?></strong><span><?=e((string)($driver['license_number']?:'License not provided'))?></span></li><?php endforeach;?></ul><?php else:?><p class="insured-detail-empty">No drivers are linked to this policy.</p><?php endif;?>
</div></div>
</article>
<?php endforeach;else:?><div class="panel insured-detail-empty">No policies are registered for this customer.</div><?php endif;?>
</section>
</main></div>
</body></html>
