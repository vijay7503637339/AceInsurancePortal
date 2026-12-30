<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/bootstrap.php';

use AcePortal\Auth;
use AcePortal\CoverageSelection;
use AcePortal\Crud;
use AcePortal\PolicyCoverageStatus;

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

foreach ($policies as &$policy) {
    $decoded = json_decode((string)($policy['coverage_data'] ?? ''), true);
    $policy['coverage_details'] = is_array($decoded) ? $decoded : [];
}
unset($policy);

$money = static fn($value): string => $value === null || $value === '' || !is_numeric($value) ? '—' : '$' . number_format((float)$value, 2, '.', ',');
$date = static function ($value): string { if ($value === null || $value === '') return '—'; $time = strtotime((string)$value); return $time === false ? (string)$value : date('M j, Y', $time); };
$display = static function ($value): string { if ($value === null || $value === '') return '—'; if (is_bool($value)) return $value ? 'Yes' : 'No'; return is_scalar($value) ? (string)$value : '—'; };
$hasDisplayValue = static function ($value): bool {
    if ($value === null) return false;
    if (is_string($value)) return trim($value) !== '';
    if (is_array($value)) return $value !== [];
    return true;
};
$cleanDetailTree = null;
$cleanDetailTree = static function ($data) use (&$cleanDetailTree, $hasDisplayValue): array {
    if (!is_array($data)) return [];
    $clean = [];
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $value = $cleanDetailTree($value);
            if (!$value) continue;
        } elseif (!$hasDisplayValue($value)) {
            continue;
        }
        $clean[$key] = $value;
    }
    return array_is_list($data) ? array_values($clean) : $clean;
};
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

/*
 * The database stores one policy record with one or more selected coverage types.
 * For this customer profile, each selected coverage is presented as an individual
 * policy entry, while preserving the parent policy ID for edit actions.
 */
$policyCoverageEntries = [];
foreach ($policies as $policy) {
    $coverageRoot = is_array($policy['coverage_details'] ?? null) ? $policy['coverage_details'] : [];
    $coverageTypes = is_array($coverageRoot['insurance_types'] ?? null)
        ? array_values(array_unique(array_filter(array_map('strval', $coverageRoot['insurance_types']), static fn(string $type): bool => $type !== '')))
        : [];

    // Keep older policy records visible even if no insurance type was saved.
    $entryTypes = $coverageTypes ?: [null];
    foreach ($entryTypes as $coverageIndex => $coverageType) {
        $typeData = ($coverageType !== null && is_array($coverageRoot[$coverageType] ?? null))
            ? $coverageRoot[$coverageType]
            : [];

        $coveragePolicyNumber = trim((string)($typeData['policy_number'] ?? ''));
        if ($coverageType === 'automobile_liability' && $coveragePolicyNumber === '') {
            $coveragePolicyNumber = trim((string)($policy['policy_number'] ?? ''));
        }

        $coverageEffectiveDate = trim((string)($typeData['effective_date'] ?? ''));
        $coverageExpirationDate = trim((string)($typeData['expiration_date'] ?? ''));
        if ($coverageType === 'automobile_liability') {
            if ($coverageEffectiveDate === '') $coverageEffectiveDate = trim((string)($policy['effective_date'] ?? ''));
            if ($coverageExpirationDate === '') $coverageExpirationDate = trim((string)($policy['expiration_date'] ?? ''));
        }

        $carrierLetters = is_array($coverageRoot['insurance_carriers'] ?? null) ? $coverageRoot['insurance_carriers'] : [];
        $carrierLetter = strtoupper(trim((string)($coverageType !== null ? ($carrierLetters[$coverageType] ?? 'A') : 'A')));
        if (!preg_match('/^[A-F]$/', $carrierLetter)) $carrierLetter = 'A';
        $carrierField = 'insurer_' . strtolower($carrierLetter);
        $coverageCarrierName = trim((string)($policy[$carrierField . '_name'] ?? ''));
        $coverageCarrierNaic = trim((string)($policy[$carrierField . '_naic'] ?? ''));
        if ($coverageCarrierName === '' && $carrierLetter === 'A') {
            $coverageCarrierName = trim((string)($policy['carrier_name'] ?? ''));
        }

        $coverageDetailTree = [];
        if ($coverageType !== null) {
            $optionsByType = is_array($coverageRoot['coverage_options'] ?? null) ? $coverageRoot['coverage_options'] : [];
            $selectedOptions = is_array($optionsByType[$coverageType] ?? null) ? $optionsByType[$coverageType] : [];
            if ($selectedOptions) {
                $coverageDetailTree['coverage_options'] = [$coverageType => array_values($selectedOptions)];
            }

            $typeDetails = $typeData;
            unset($typeDetails['policy_number'], $typeDetails['effective_date'], $typeDetails['expiration_date'], $typeDetails['status']);
            if ($typeDetails) $coverageDetailTree['coverage_details'] = $typeDetails;

            // These fields are stored at the policy root but belong to a particular coverage.
            if ($coverageType === 'automobile_liability' && trim((string)($coverageRoot['combined_single_limit'] ?? '')) !== '') {
                $coverageDetailTree['combined_single_limit'] = $coverageRoot['combined_single_limit'];
            }
            if ($coverageType === 'commercial_general_liability' && trim((string)($coverageRoot['aggregate_other_description'] ?? '')) !== '') {
                $coverageDetailTree['aggregate_other_description'] = $coverageRoot['aggregate_other_description'];
            }
            if (in_array($coverageType, ['umbrella_liability', 'excess_liability'], true) && trim((string)($coverageRoot['deductible_retention_amount'] ?? '')) !== '') {
                $coverageDetailTree['deductible_retention_amount'] = $coverageRoot['deductible_retention_amount'];
            }
            if ($coverageType === 'workers_compensation_employers_liability') {
                if (trim((string)($coverageRoot['workers_compensation_other_text'] ?? '')) !== '') {
                    $coverageDetailTree['workers_compensation_other_text'] = $coverageRoot['workers_compensation_other_text'];
                }
                if (trim((string)($coverageRoot['workers_compensation_excluded'] ?? '')) !== '') {
                    $coverageDetailTree['workers_compensation_excluded'] = $coverageRoot['workers_compensation_excluded'];
                }
            }
        } else {
            // For legacy rows, keep the full saved coverage data available in the details drawer.
            $coverageDetailTree = $coverageRoot;
        }

        // Remove empty saved values so the details panel never shows blank labels.
        $coverageDetailTree = $cleanDetailTree($coverageDetailTree);

        $coverageStatus = $coverageType !== null
            ? PolicyCoverageStatus::forCoverage($coverageRoot, $coverageType, $policy['expiration_date'] ?? null)
            : null;

        $policyCoverageEntries[] = [
            'policy' => $policy,
            'status' => $coverageStatus,
            'coverage_type' => $coverageType,
            'coverage_label' => $coverageType !== null
                ? ($coverageLabelMap[$coverageType] ?? ucwords(str_replace('_', ' ', $coverageType)))
                : (trim((string)($policy['business_line'] ?? '')) ?: 'Insurance Policy'),
            'policy_number' => $coveragePolicyNumber,
            'effective_date' => $coverageEffectiveDate,
            'expiration_date' => $coverageExpirationDate,
            'carrier_name' => $coverageCarrierName,
            'carrier_naic' => $coverageCarrierNaic,
            'detail_tree' => $coverageDetailTree,
            // Linked vehicles/drivers belong to the parent policy record; show them once.
            'show_related' => $coverageIndex === 0,
        ];
    }
}
$policyCoverageCount = count($policyCoverageEntries);
$activePolicyCoverageCount = count(array_filter(
    $policyCoverageEntries,
    static fn(array $entry): bool => ($entry['status'] ?? null) === 'active'
));
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e((string)$customer['legal_name'])?> · Insured Details</title><link rel="stylesheet" href="<?=e(appUrl('/assets/app.css?v=20261222-2'))?>"></head>
<body class="insured-detail-page">
<header class="topbar"><div><strong>ACE Insurance</strong><span>Agency Portal</span></div><div><?=e($u['full_name'])?> · <?=e($u['role'])?> <a class="btn light small-btn" href="<?=e(appUrl('/agency/change-password.php'))?>">Change Password</a><a class="btn light small-btn" href="<?=e(appUrl('/logout.php'))?>">Logout</a></div></header>
<div class="layout">
<aside class="sidebar">
<a href="<?=e(appUrl('/agency/index.php'))?>">Dashboard</a><a href="<?=e(appUrl('/agency/finance.php'))?>">Finance Billing Manage</a><a href="<?=e(appUrl('/agency/claims.php'))?>">Claims Management</a>
<?php foreach(['insureds'=>'Insured Customers','vehicles'=>'Vehicles','policies'=>'Policies','drivers'=>'Drivers'] as $key=>$module):?><a class="<?=$key==='insureds'?'selected':''?>" href="<?=e(appUrl('/agency/crud.php?entity='.$key))?>"><?=e($module)?></a><?php endforeach;?>
    <a href="<?=e(appUrl('/agency/endorsements.php'))?>">Endorsements</a>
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
<div class="insured-detail-stat"><span>Policies</span><strong><?=$policyCoverageCount?></strong><small><?=$activePolicyCoverageCount?> active</small></div>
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
<?php if($vehicles):?><div class="table-wrap insured-detail-table-wrap"><table class="insured-detail-table has-sticky-actions"><thead><tr><th>Vehicle Type</th><th>VIN</th><th>Unit</th><th>Vehicle</th><th class="vehicle-value-column">Vehicle Value</th><th>Year</th><th>Coverages</th><th>Status</th><th class="sticky-action-column">Actions</th></tr></thead><tbody>
<?php foreach($vehicles as $vehicle):$vehicleCoverages=CoverageSelection::labels($vehicle['coverage_selections']??[]);$valueOnlyVehicle=Crud::isValueOnlyVehicleType((string)($vehicle['vehicle_type']??''));?>
<tr><td><?=e((string)($vehicle['vehicle_type']?:'—'))?></td><td class="mono"><?php if(!$valueOnlyVehicle):?><?=e((string)($vehicle['vin']??''))?><?php endif;?></td><td><?php if(!$valueOnlyVehicle):?><?=e((string)($vehicle['unit_number']?:'—'))?><?php endif;?></td><td><?php if(!$valueOnlyVehicle):?><strong><?=e(trim((string)($vehicle['make']??'').' '.(string)($vehicle['model']??'')) ?: '—')?></strong><?php endif;?></td><td class="vehicle-value-cell"><?=$money($vehicle['value_amount']??null)?></td><td><?php if(!$valueOnlyVehicle):?><?=e((string)($vehicle['model_year']?:'—'))?><?php endif;?></td><td><?php if(!$valueOnlyVehicle):?><?php if($vehicleCoverages):?><div class="insured-detail-tags"><?php foreach($vehicleCoverages as $coverage):?><span><?=e($coverage)?></span><?php endforeach;?></div><?php else:?>—<?php endif;?><?php endif;?></td><td><?php if(!$valueOnlyVehicle):?><span class="status-pill <?=$vehicle['status']==='active'?'is-active':'is-inactive'?>"><?=e(ucfirst((string)$vehicle['status']))?></span><?php endif;?></td><td class="sticky-action-column"><div class="insured-detail-row-actions"><a class="btn light small-btn" href="<?=e(appUrl('/agency/crud.php?entity=vehicles&action=edit&id='.(int)$vehicle['id']))?>">Edit</a><form method="post" onsubmit="return confirm('Permanently delete this vehicle?')"><input type="hidden" name="_csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="delete_vehicle"><input type="hidden" name="record_id" value="<?=(int)$vehicle['id']?>"><button class="btn light small-btn insured-detail-delete" type="submit">Delete</button></form></div></td></tr>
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
<div class="insured-detail-section-heading"><div><span class="insured-detail-eyebrow">INSURANCE</span><h2>Policies</h2></div><span class="count-pill"><?=$policyCoverageCount?> total</span></div>
<?php if($policyCoverageEntries):foreach($policyCoverageEntries as $coverageEntry):$policy=$coverageEntry['policy'];?>
<article class="panel insured-detail-policy-card">
<header class="insured-detail-policy-header"><div><span class="insured-detail-eyebrow"><?=e($coverageEntry['coverage_label'])?></span><?php if($hasDisplayValue($coverageEntry['policy_number'])):?><h3><?=e($coverageEntry['policy_number'])?></h3><?php endif;?><p><?=e($coverageEntry['coverage_label'])?><?=trim((string)($policy['business_line']??''))!==''?' · '.e((string)$policy['business_line']):''?></p></div><div class="insured-detail-policy-actions"><?php if($coverageEntry['status']!==null):?><span class="status-pill coverage-status-pill <?=e(PolicyCoverageStatus::cssClass($coverageEntry['status']))?>"><?=e(ucfirst($coverageEntry['status']))?></span><?php endif;?><a class="btn light small-btn" href="<?=e(appUrl('/agency/crud.php?entity=policies&action=edit&id='.(int)$policy['id']))?>">Edit Policy</a></div></header>
<div class="insured-detail-info-grid insured-detail-policy-grid">
<?php if($hasDisplayValue($coverageEntry['carrier_name'])):?>
<div class="insured-detail-info-item"><span>Insurance Carrier</span><strong><?=e($coverageEntry['carrier_name'])?></strong></div>
<?php endif;?>
<?php if($hasDisplayValue($coverageEntry['carrier_naic'])):?>
<div class="insured-detail-info-item"><span>NAIC</span><strong><?=e($coverageEntry['carrier_naic'])?></strong></div>
<?php endif;?>
<?php foreach(['Broker Name'=>'broker_name','Finance Company'=>'finance_company'] as $fieldLabel=>$field):$fieldValue=$policy[$field]??null;if($hasDisplayValue($fieldValue)):?>
<div class="insured-detail-info-item"><span><?=e($fieldLabel)?></span><strong><?=e($display($fieldValue))?></strong></div>
<?php endif;endforeach;?>
<?php if($hasDisplayValue($coverageEntry['effective_date'])):?>
<div class="insured-detail-info-item"><span>Effective Date</span><strong><?=e($date($coverageEntry['effective_date']))?></strong></div>
<?php endif;?>
<?php if($hasDisplayValue($coverageEntry['expiration_date'])):?>
<div class="insured-detail-info-item"><span>Expiration Date</span><strong><?=e($date($coverageEntry['expiration_date']))?></strong></div>
<?php endif;?>
<?php foreach(['Written Premium'=>'written_premium','Estimated Fee'=>'estimated_fee','Estimated Tax'=>'estimated_tax','Total Premium'=>'total_premium'] as $fieldLabel=>$field):$fieldValue=$policy[$field]??null;if($fieldValue!==null&&$fieldValue!==''&&is_numeric($fieldValue)):?>
<div class="insured-detail-info-item"><span>Package <?=e($fieldLabel)?></span><strong><?=$money($fieldValue)?></strong></div>
<?php endif;endforeach;?>
<?php foreach(['Certificate Number'=>'certificate_number','Revision Number'=>'revision_number','Notes'=>'notes'] as $fieldLabel=>$field):$fieldValue=$policy[$field]??null;if($hasDisplayValue($fieldValue)):?>
<div class="insured-detail-info-item"><span><?=e($fieldLabel)?></span><strong><?=e($display($fieldValue))?></strong></div>
<?php endif;endforeach;?>
</div>
<?php if($coverageEntry['detail_tree']):?>
<div class="insured-detail-subsection"><div class="insured-detail-section-heading"><h4><?=e($coverageEntry['coverage_label'])?> Details</h4></div>
<details class="insured-detail-coverage-details" open><summary>View coverage options, limits and saved details</summary><?=$renderTree($coverageEntry['detail_tree'])?></details>
</div>
<?php endif;?>

</article>
<?php endforeach;else:?><div class="panel insured-detail-empty">No policies are registered for this customer.</div><?php endif;?>
</section>
</main></div>
</body></html>
