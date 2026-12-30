<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use AcePortal\Auth;

$u = Auth::requireRoles(['admin','staff']);
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(404);
    exit('Endorsement not found.');
}

$q = db()->prepare(
    'SELECT e.*, i.legal_name, i.dot_number, i.email AS customer_email,
            p.id AS linked_policy_id, p.business_line,
            u.full_name AS actor_name
     FROM endorsements e
     INNER JOIN insureds i ON i.id = e.insured_id
     LEFT JOIN policies p ON p.id = e.policy_id
     LEFT JOIN users u ON u.id = e.actor_user_id
     WHERE e.id = :id
     LIMIT 1'
);
$q->execute(['id' => (int)$id]);
$endorsement = $q->fetch();
if (!$endorsement) {
    http_response_code(404);
    exit('Endorsement not found.');
}

$changes = json_decode((string)($endorsement['changes_json'] ?? ''), true);
$changes = is_array($changes) ? $changes : [];
$detail = is_array($changes['detail'] ?? null) ? $changes['detail'] : [];

$categoryLabels = ['driver'=>'Driver','vehicle'=>'Vehicle','policy'=>'Policy'];
$actionLabels = [
    'driver'=>['add'=>'Add Driver','remove'=>'Remove Driver'],
    'vehicle'=>['add'=>'Add Vehicle','remove'=>'Remove Vehicle','value_update'=>'Update Vehicle Value'],
    'policy'=>[
        'amount_update'=>'Update Policy Amount',
        'coverage_add'=>'Add Coverage',
        'coverage_remove'=>'Remove Coverage',
        'coverage_amount_update'=>'Update Coverage Amount'
    ]
];
$coverageLabels = [
    'commercial_general_liability'=>'Commercial General Liability',
    'automobile_liability'=>'Automobile Liability',
    'physical_damage'=>'Physical Damage',
    'motor_truck_cargo'=>'Motor Truck Cargo',
    'umbrella_liability'=>'Umbrella Liability',
    'excess_liability'=>'Excess Liability',
    'workers_compensation_employers_liability'=>"Workers Compensation & Employers' Liability"
];
$optionLabels = [
    'claims_made'=>'Claims-Made',
    'occur'=>'Occur',
    'aggregate_policy'=>'Aggregate: Policy',
    'aggregate_project'=>'Aggregate: Project',
    'aggregate_location'=>'Aggregate: Location',
    'any_auto'=>'Any Auto',
    'all_owned_autos'=>'All Owned Autos',
    'hired_autos'=>'Hired Autos',
    'scheduled_autos'=>'Scheduled Autos',
    'non_owned_autos'=>'Non-Owned Autos',
    'deductible'=>'Deductible',
    'retention'=>'Retention',
    'per_statute'=>'Per Statute',
    'other'=>'Other'
];

$labelFor = static function(string $key) use ($coverageLabels, $optionLabels): string {
    if (isset($coverageLabels[$key])) return $coverageLabels[$key];
    if (isset($optionLabels[$key])) return $optionLabels[$key];
    return ucwords(str_replace('_', ' ', $key));
};
$moneyKeys = [
    'value_amount','written_premium','estimated_fee','estimated_tax','total_premium',
    'combined_single_limit','each_occurrence','damage_to_rented_premises','medical_expense',
    'personal_advertising_injury','general_aggregate','products_completed_operations_aggregate',
    'amount','deductible_retention_amount'
];
$formatDate = static function($value): string {
    if ($value === null || $value === '') return 'Not set';
    $time = strtotime((string)$value);
    return $time === false ? (string)$value : date('M j, Y', $time);
};
$formatValue = static function(string $key, $value) use ($moneyKeys, $formatDate): string {
    if ($value === null || $value === '') return 'Not set';
    if ($key === 'is_excluded') return (int)$value === 1 ? 'Yes' : 'No';
    if (in_array($key, ['date_of_birth','effective_date','expiration_date','created_at','updated_at'], true)) {
        return $formatDate($value);
    }
    if (in_array($key, $moneyKeys, true) && is_numeric($value)) {
        return '$'.number_format((float)$value, 2, '.', ',');
    }
    if ($key === 'status') return ucfirst((string)$value);
    if (is_bool($value)) return $value ? 'Yes' : 'No';
    return is_scalar($value) ? (string)$value : 'Not available';
};
$parseJsonArray = static function($value): array {
    if (is_array($value)) return $value;
    if (!is_string($value) || trim($value) === '') return [];
    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : [];
};
$renderChips = static function(array $items) use ($labelFor): string {
    if (!$items) return '<span class="ev-muted">None recorded</span>';
    $html = '<div class="ev-chips">';
    foreach ($items as $item) {
        if (!is_scalar($item)) continue;
        $key = (string)$item;
        $html .= '<span>'.e($labelFor($key)).'</span>';
    }
    return $html.'</div>';
};
$renderStructured = function(array $data) use (&$renderStructured, $labelFor, $formatValue, $parseJsonArray, $renderChips): string {
    if (!$data) return '<p class="ev-muted">No additional details recorded.</p>';
    if (array_is_list($data)) return $renderChips($data);

    $skip = ['coverage_data_snapshot','id','insured_id','created_by','updated_at','created_at'];
    $html = '<div class="ev-detail-rows">';
    foreach ($data as $key => $value) {
        $key = (string)$key;
        if (in_array($key, $skip, true) || $value === null || $value === '') continue;
        $caption = $labelFor($key);
        if ($key === 'coverage_selections' && is_string($value)) {
            $html .= '<div class="ev-detail-row"><span>'.e($caption).'</span>'.$renderChips($parseJsonArray($value)).'</div>';
        } elseif (is_array($value)) {
            if (array_is_list($value)) {
                $html .= '<div class="ev-detail-row ev-detail-row-stack"><span>'.e($caption).'</span>'.$renderChips($value).'</div>';
            } else {
                $html .= '<section class="ev-detail-subgroup"><h4>'.e($caption).'</h4>'.$renderStructured($value).'</section>';
            }
        } else {
            $html .= '<div class="ev-detail-row"><span>'.e($caption).'</span><strong>'.e($formatValue($key, $value)).'</strong></div>';
        }
    }
    return $html.'</div>';
};

$renderRecordCard = static function(string $heading, $record, string $recordType) use ($formatValue, $renderChips, $parseJsonArray): string {
    if (!is_array($record) || !$record) {
        return '<section class="ev-record-card"><h3>'.e($heading).'</h3><p class="ev-muted">No previous record was available. This was a new record.</p></section>';
    }
    $driverFields = [
        'full_name'=>'Driver Name',
        'license_number'=>'License Number',
        'license_state'=>'License State',
        'date_of_birth'=>'Date of Birth',
        'is_excluded'=>'Excluded',
        'coverage_selections'=>'Insurance Coverages',
        'status'=>'Status'
    ];
    $vehicleFields = [
        'vehicle_type'=>'Vehicle Type',
        'vin'=>'VIN',
        'unit_number'=>'Unit Number',
        'make'=>'Make',
        'model'=>'Model',
        'model_year'=>'Model Year',
        'value_amount'=>'Vehicle Value',
        'coverage_selections'=>'Insurance Coverages',
        'status'=>'Status'
    ];
    $fields = $recordType === 'driver' ? $driverFields : $vehicleFields;
    $html = '<section class="ev-record-card"><h3>'.e($heading).'</h3><div class="ev-detail-rows">';
    foreach ($fields as $key => $caption) {
        if (!array_key_exists($key, $record)) continue;
        $value = $record[$key];
        if ($key === 'coverage_selections') {
            $html .= '<div class="ev-detail-row ev-detail-row-stack"><span>'.e($caption).'</span>'.$renderChips($parseJsonArray($value)).'</div>';
        } else {
            $html .= '<div class="ev-detail-row"><span>'.e($caption).'</span><strong>'.e($formatValue($key, $value)).'</strong></div>';
        }
    }
    return $html.'</div></section>';
};

$renderPolicySide = static function(string $heading, $side) use ($renderChips, $renderStructured, $formatValue, $parseJsonArray): string {
    $side = is_array($side) ? $side : [];
    $html = '<section class="ev-record-card"><h3>'.e($heading).'</h3>';
    if (isset($side['insurance_types']) && is_array($side['insurance_types'])) {
        $html .= '<div class="ev-policy-line"><span>Policy Coverages</span>'.$renderChips($side['insurance_types']).'</div>';
    }
    if (isset($side['insurance_carrier']) && is_scalar($side['insurance_carrier'])) {
        $html .= '<div class="ev-detail-row"><span>Insurer Letter</span><strong>'.e((string)$side['insurance_carrier']).'</strong></div>';
    }
    if (isset($side['combined_single_limit'])) {
        $html .= '<div class="ev-detail-row"><span>Combined Single Limit</span><strong>'.e($formatValue('combined_single_limit',$side['combined_single_limit'])).'</strong></div>';
    }
    if (isset($side['policy_dates']) && is_array($side['policy_dates'])) {
        $html .= '<section class="ev-detail-subgroup"><h4>Policy Dates</h4>'.$renderStructured($side['policy_dates']).'</section>';
    }
    if (array_key_exists('coverage',$side)) {
        $html .= '<section class="ev-detail-subgroup"><h4>Coverage Details</h4>'.$renderStructured(is_array($side['coverage']) ? $side['coverage'] : []).'</section>';
    }
    return $html.'</section>';
};

$amountChanges = is_array($detail['amount_changes'] ?? null) ? $detail['amount_changes'] : [];
$category = (string)($endorsement['category'] ?? '');
$actionType = (string)($endorsement['action_type'] ?? '');
$categoryLabel = $categoryLabels[$category] ?? ucfirst($category);
$actionLabel = $actionLabels[$category][$actionType] ?? ucwords(str_replace('_',' ',$actionType));
$summary = (string)($changes['summary'] ?? $endorsement['summary'] ?? '');
$beforeRecord = $detail[$category.'_before'] ?? ($changes['before'] ?? null);
$afterRecord = $detail[$category.'_after'] ?? ($changes['after'] ?? null);
$policyBefore = $detail['before'] ?? null;
$policyAfter = $detail['after'] ?? null;
$emailStatus = (string)($endorsement['email_status'] ?? 'pending');
$endorsementStatus = strtolower((string)($endorsement['status'] ?? 'open'));
if (!in_array($endorsementStatus, ['open','closed'], true)) $endorsementStatus = 'open';
$emailStatusLabel = ucwords(str_replace('_',' ',$emailStatus));
$processedBy = trim((string)($endorsement['actor_name'] ?? ''));
if ($processedBy === '') $processedBy = 'Deleted user';

$subject = $categoryLabel.' · '.$actionLabel;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e((string)$endorsement['endorsement_number'])?> · Endorsement Details</title>
<link rel="stylesheet" href="<?=e(appUrl('/assets/app.css?v=20261204-8'))?>">
</head>
<body class="endorsement-view-page">
<header class="topbar">
  <div><strong>ACE Insurance</strong><span>Agency Portal</span></div>
  <div><?=e($u['full_name'])?> · <?=e($u['role'])?> <a class="btn light small-btn" href="<?=e(appUrl('/agency/change-password.php'))?>">Change Password</a><a class="btn light small-btn" href="<?=e(appUrl('/logout.php'))?>">Logout</a></div>
</header>
<div class="layout">
  <aside class="sidebar">
    <a href="<?=e(appUrl('/agency/index.php'))?>">Dashboard</a>
    <a href="<?=e(appUrl('/agency/finance.php'))?>">Finance Billing Manage</a>
    <a href="<?=e(appUrl('/agency/claims.php'))?>">Claims Management</a>
    
    <?php foreach(['insureds'=>'Insured Customers','vehicles'=>'Vehicles','policies'=>'Policies','drivers'=>'Drivers'] as $key=>$module):?>
      <a href="<?=e(appUrl('/agency/crud.php?entity='.$key))?>"><?=e($module)?></a>
    <?php endforeach;?>
    <a href="<?=e(appUrl('/agency/endorsements.php'))?>" class="selected">Endorsements</a>
    <?php if($u['role']==='admin'):?>
      <a href="<?=e(appUrl('/agency/own-company.php'))?>">Own Company</a>
      <a href="<?=e(appUrl('/agency/staff.php'))?>">Staff Accounts</a>
      <a href="<?=e(appUrl('/agency/audit-logs.php'))?>">Activity Logs</a>
    <?php endif;?>
    
  </aside>
  <main class="main ev-main">
    <div class="page-title">
      <div><h1>Endorsement Details</h1><p class="muted">A readable summary of the requested policy change. Internal data is not shown here.</p></div>
      <a class="btn light" href="<?=e(appUrl('/agency/endorsements.php'))?>">← Back to Endorsements</a>
    </div>

    <section class="panel ev-hero">
      <div>
        <span class="ev-eyebrow">ENDORSEMENT NUMBER</span>
        <h2><?=e((string)$endorsement['endorsement_number'])?></h2>
        <p><?=e($summary !== '' ? $summary : 'No summary was recorded.')?></p>
      </div>
      <div class="ev-hero-badges"><span class="ev-category-pill"><?=e($subject)?></span><span class="endorsement-record-status is-<?=e($endorsementStatus)?>"><?=e(ucfirst($endorsementStatus))?></span></div>
    </section>

    <section class="panel ev-section">
      <div class="ev-section-heading"><h2>Endorsement Information</h2><span class="endorsement-record-status is-<?=e($endorsementStatus)?>"><?=e(ucfirst($endorsementStatus))?></span></div>
      <div class="ev-info-grid">
        <div><span>Customer</span><strong><?=e((string)$endorsement['legal_name'])?></strong><small>DOT <?=e((string)$endorsement['dot_number'])?></small></div>
        <div><span>Policy Record</span><strong><?=!empty($endorsement['linked_policy_id'])?'#'.(int)$endorsement['linked_policy_id']:'Not linked'?></strong><small><?=e((string)($endorsement['business_line'] ?? ''))?></small></div>
        <div><span>Processed By</span><strong><?=e($processedBy)?></strong><small><?=e(ucfirst((string)($endorsement['actor_role'] ?? '')))?></small></div>
        <div><span>Processed On</span><strong><?=e($formatDate($endorsement['created_at'] ?? null))?></strong><small><?=e((string)($endorsement['created_at'] ?? ''))?></small></div>
        <div><span>Email Status</span><strong><span class="endorsement-email-status is-<?=e($emailStatus)?>"><?=e($emailStatusLabel)?></span></strong><small><?=e((string)($endorsement['email_to'] ?? 'No recipient email'))?></small></div>
        <div><span>Change Area</span><strong><?=e($categoryLabel)?></strong><small><?=e($actionLabel)?></small></div>
      </div>
      <?php if(!empty($endorsement['email_error'])):?><div class="ev-email-note"><strong>Email could not be confirmed:</strong> <?=e((string)$endorsement['email_error'])?></div><?php endif;?>
    </section>

    <section class="panel ev-section">
      <div class="ev-section-heading"><h2>Change Summary</h2></div>
      <p class="ev-summary-text"><?=e($summary !== '' ? $summary : 'No change summary was recorded.')?></p>
      <?php if(!empty($detail['record_action'])):?><span class="ev-note-pill"><?=e(ucfirst((string)$detail['record_action']))?></span><?php endif;?>
      <?php if($amountChanges):?>
        <div class="ev-table-wrap"><table class="ev-change-table">
          <thead><tr><th>Field</th><th>Previous Value</th><th>Updated Value</th></tr></thead>
          <tbody>
          <?php foreach($amountChanges as $field=>$change):if(!is_array($change))continue;?>
            <tr><td><?=e((string)($change['label'] ?? ucwords(str_replace('_',' ',(string)$field))))?></td><td><?=e($formatValue((string)$field,$change['before'] ?? null))?></td><td><strong><?=e($formatValue((string)$field,$change['after'] ?? null))?></strong></td></tr>
          <?php endforeach;?>
          </tbody>
        </table></div>
      <?php elseif(in_array($category,['driver','vehicle'],true)):?>
        <div class="ev-record-grid">
          <?=$renderRecordCard('Previous Record',$beforeRecord,$category)?>
          <?=$renderRecordCard('Updated Record',$afterRecord,$category)?>
        </div>
      <?php elseif($category === 'policy' && (is_array($policyBefore) || is_array($policyAfter))):?>
        <div class="ev-record-grid">
          <?=$renderPolicySide('Before Change',$policyBefore)?>
          <?=$renderPolicySide('After Change',$policyAfter)?>
        </div>
      <?php else:?>
        <p class="ev-muted">No additional field-level details were saved for this endorsement.</p>
      <?php endif;?>
    </section>

    <div class="ev-bottom-actions">
      <a class="btn light" href="<?=e(appUrl('/agency/endorsements.php'))?>">← Back to Endorsements</a>
    </div>
  </main>
</div>
</body>
</html>
