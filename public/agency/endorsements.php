<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use AcePortal\Auth;
use AcePortal\Crud;
use AcePortal\CoverageSelection;
use AcePortal\PolicyCoverageStatus;

$u = Auth::requireRoles(['admin','staff']);
$error = null;
$flash = getFlash();
$form = $_POST ?: [];
$pageMode = strtolower(trim((string)($_GET['mode'] ?? 'list')));
if (!in_array($pageMode, ['list','create'], true)) $pageMode = 'list';
$insuredIdRaw = filter_var($_GET['insured_id'] ?? $form['insured_id'] ?? null, FILTER_VALIDATE_INT);
$insuredId = ($insuredIdRaw && $insuredIdRaw > 0) ? (int)$insuredIdRaw : 0;

$customers = db()->query("SELECT id, legal_name, dot_number, email, status FROM insureds WHERE status <> 'inactive' ORDER BY legal_name")->fetchAll();
$customer = null;
$policies = [];
$drivers = [];
$vehicles = [];
$selectedPolicy = null;

if ($insuredId > 0) {
    $q = db()->prepare('SELECT * FROM insureds WHERE id = :id LIMIT 1');
    $q->execute(['id' => $insuredId]);
    $customer = $q->fetch() ?: null;
    if (!$customer) {
        $insuredId = 0;
    } else {
        $q = db()->prepare("SELECT id, policy_number, business_line, status, effective_date, expiration_date, written_premium, estimated_fee, estimated_tax, total_premium, coverage_data FROM policies WHERE insured_id = :insured_id ORDER BY CASE WHEN status = 'active' THEN 0 ELSE 1 END, id DESC");
        $q->execute(['insured_id' => $insuredId]);
        $policies = $q->fetchAll();

        $q = db()->prepare("SELECT id, full_name, license_number, license_state, date_of_birth, is_excluded FROM drivers WHERE insured_id = :insured_id AND status = 'active' ORDER BY full_name");
        $q->execute(['insured_id' => $insuredId]);
        $drivers = $q->fetchAll();

        $q = db()->prepare("SELECT id, vin, unit_number, vehicle_type, make, model, model_year, value_amount FROM vehicles WHERE insured_id = :insured_id AND status = 'active' ORDER BY id DESC");
        $q->execute(['insured_id' => $insuredId]);
        $vehicles = $q->fetchAll();

        $policyIdRaw = filter_var($_GET['policy_id'] ?? $form['policy_id'] ?? null, FILTER_VALIDATE_INT);
        $policyId = ($policyIdRaw && $policyIdRaw > 0) ? (int)$policyIdRaw : 0;
        foreach ($policies as $row) {
            if ((int)$row['id'] === $policyId) {
                $selectedPolicy = $row;
                break;
            }
        }
        if (!$selectedPolicy && $policies) $selectedPolicy = $policies[0];
    }
}

$selectedCoverageKeys = [];
$selectedPolicyCoverageData = [];
if ($selectedPolicy && !empty($selectedPolicy['coverage_data'])) {
    $decodedSelectedCoverage = json_decode((string)$selectedPolicy['coverage_data'], true);
    if (is_array($decodedSelectedCoverage)) {
        $selectedPolicyCoverageData = $decodedSelectedCoverage;
        if (is_array($selectedPolicyCoverageData['insurance_types'] ?? null)) {
            $selectedCoverageKeys = array_values(array_unique(array_map('strval', $selectedPolicyCoverageData['insurance_types'])));
        }
    }
}

$coverageTypes = [
    'commercial_general_liability' => 'Commercial General Liability',
    'automobile_liability' => 'Automobile Liability',
    'physical_damage' => 'Physical Damage',
    'motor_truck_cargo' => 'Motor Truck Cargo',
    'umbrella_liability' => 'Umbrella Liability',
    'excess_liability' => 'Excess Liability',
    'workers_compensation_employers_liability' => "Workers Compensation & Employers' Liability"
];
$addableCoverageKeys = ['commercial_general_liability','automobile_liability','physical_damage','motor_truck_cargo'];
$addableCoverageTypes = array_intersect_key($coverageTypes, array_flip($addableCoverageKeys));
$defaultEndorsementCoverageKeys = CoverageSelection::normalize($selectedPolicyCoverageData['insurance_types'] ?? []);

function endorsementAmount($raw, string $label): string {
    $value = trim((string)$raw);
    $normalized = preg_replace('/[,$\s]/', '', $value) ?? '';
    if ($normalized === '' || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $normalized)) {
        throw new InvalidArgumentException($label.' must be a valid amount (up to 12 digits and 2 decimals).');
    }
    return $normalized;
}

function endorsementDate($raw, string $label): ?string {
    $value = trim((string)$raw);
    if ($value === '') return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new InvalidArgumentException($label.' must be a valid date.');
    }
    return $value;
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array((string)($_POST['endorsement_action'] ?? ''), ['set_status', 'delete'], true)
) {
    verifyCsrf();
    $endorsementAction = (string)$_POST['endorsement_action'];
    try {
        $recordId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$recordId || $recordId < 1) {
            throw new InvalidArgumentException('Invalid endorsement ID.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $recordQuery = $pdo->prepare(
                'SELECT id, endorsement_number, status, summary
                 FROM endorsements
                 WHERE id = :id
                 LIMIT 1
                 FOR UPDATE'
            );
            $recordQuery->execute(['id' => (int)$recordId]);
            $record = $recordQuery->fetch();
            if (!$record) {
                throw new InvalidArgumentException('Endorsement not found. Refresh the list and try again.');
            }

            if ($endorsementAction === 'set_status') {
                $newStatus = strtolower(trim((string)($_POST['endorsement_status'] ?? '')));
                if (!in_array($newStatus, ['open', 'closed'], true)) {
                    throw new InvalidArgumentException('Select Open or Closed as the endorsement status.');
                }

                $oldStatus = strtolower((string)($record['status'] ?? 'open'));
                if (!in_array($oldStatus, ['open', 'closed'], true)) $oldStatus = 'open';
                if ($newStatus !== $oldStatus) {
                    $statusUpdate = $pdo->prepare('UPDATE endorsements SET status = :status WHERE id = :id');
                    $statusUpdate->execute(['status' => $newStatus, 'id' => (int)$record['id']]);
                    audit(
                        'update',
                        'endorsements',
                        (int)$record['id'],
                        (string)$record['endorsement_number'].' · Status changed from '.ucfirst($oldStatus).' to '.ucfirst($newStatus)
                    );
                }
            } else {
                if ((string)($_POST['confirm_delete'] ?? '') !== '1') {
                    throw new InvalidArgumentException('Confirm that you want to delete this endorsement record.');
                }

                $delete = $pdo->prepare('DELETE FROM endorsements WHERE id = :id');
                $delete->execute(['id' => (int)$record['id']]);
                if ($delete->rowCount() !== 1) {
                    throw new RuntimeException('The endorsement could not be deleted. Refresh the list and try again.');
                }

                // Audit log is retained separately from the deleted endorsement row.
                $auditSummary = (string)$record['endorsement_number'].' · Deleted endorsement history: '.mb_substr((string)$record['summary'], 0, 350);
                audit('delete', 'endorsements', (int)$record['id'], mb_substr($auditSummary, 0, 500));
            }
            $pdo->commit();
        } catch (Throwable $actionException) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $actionException;
        }

        $returnStaffId = filter_var($_POST['return_staff_id'] ?? 0, FILTER_VALIDATE_INT);
        $returnQuery = ($returnStaffId !== false && $returnStaffId !== null && $returnStaffId > 0)
            ? '?staff_id='.(int)$returnStaffId
            : '';
        if ($endorsementAction === 'delete') {
            flash('success', 'Endorsement '.$record['endorsement_number'].' deleted from the history. The original policy, driver or vehicle change was not reversed.');
        } else {
            $newStatusLabel = ucfirst(strtolower((string)($_POST['endorsement_status'] ?? '')));
            flash('success', 'Endorsement '.$record['endorsement_number'].' status is now '.$newStatusLabel.'.');
        }
        redirect('/agency/endorsements.php'.$returnQuery);
    } catch (Throwable $exception) {
        error_log('Endorsement action failed: '.$exception->getMessage());
        $error = $exception instanceof RuntimeException || $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'Could not update this endorsement. Check the server error log.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        if (!$customer) throw new InvalidArgumentException('Select a valid customer first.');
        $policyId = filter_var($_POST['policy_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$policyId || $policyId < 1) throw new InvalidArgumentException('Select the policy this endorsement applies to.');

        $q = db()->prepare('SELECT * FROM policies WHERE id = :id AND insured_id = :insured_id LIMIT 1');
        $q->execute(['id' => (int)$policyId, 'insured_id' => $insuredId]);
        $policy = $q->fetch();
        if (!$policy) throw new InvalidArgumentException('The selected policy does not belong to this customer.');

        $endorsementStatus = strtolower(trim((string)($_POST['endorsement_status'] ?? 'open')));
        if (!in_array($endorsementStatus, ['open','closed'], true)) throw new InvalidArgumentException('Select Open or Closed as the endorsement status.');
        $category = trim((string)($_POST['category'] ?? ''));
        $actionType = trim((string)($_POST['action_type'] ?? ''));
        $summary = '';
        $subjectType = $category;
        $subjectId = null;
        $before = null;
        $after = null;
        $detail = [];
        $pdo = db();

        $pdo->beginTransaction();
        try {
            if ($category === 'driver') {
                if ($actionType === 'add') {
                    $driverCoverageSelections = CoverageSelection::validate($_POST['driver_coverage_selections'] ?? []);
                    $driverCoverageJson = json_encode($driverCoverageSelections, JSON_THROW_ON_ERROR);
                    $name = trim((string)($_POST['driver_full_name'] ?? ''));
                    $license = trim((string)($_POST['driver_license_number'] ?? ''));
                    $state = trim((string)($_POST['driver_license_state'] ?? ''));
                    $dob = endorsementDate($_POST['driver_date_of_birth'] ?? '', 'Driver date of birth');
                    $excluded = (string)($_POST['driver_is_excluded'] ?? '0');
                    if ($name === '') throw new InvalidArgumentException('Enter the new driver name.');
                    if (!in_array($excluded, ['0','1'], true)) throw new InvalidArgumentException('Select whether the driver is excluded.');
                    if ($state !== '' && !in_array($state, Crud::US_LICENSE_STATES, true)) throw new InvalidArgumentException('Select a valid U.S. license state.');

                    $existingDriver = null;
                    if ($license !== '') {
                        $existingQuery = $pdo->prepare('SELECT * FROM drivers WHERE insured_id = :insured_id AND license_number = :license_number ORDER BY id DESC LIMIT 1 FOR UPDATE');
                        $existingQuery->execute(['insured_id' => $insuredId, 'license_number' => $license]);
                        $existingDriver = $existingQuery->fetch() ?: null;
                    }
                    if ($existingDriver && (string)$existingDriver['status'] === 'active') {
                        throw new InvalidArgumentException('This driver license is already active for this customer.');
                    }
                    if ($existingDriver) {
                        $before = $existingDriver;
                        $subjectId = (int)$existingDriver['id'];
                        $q = $pdo->prepare("UPDATE drivers SET full_name = :full_name, license_number = :license_number, license_state = :license_state, date_of_birth = :date_of_birth, is_excluded = :is_excluded, coverage_selections = :coverage_selections, status = 'active' WHERE id = :id AND insured_id = :insured_id");
                        $q->execute([
                            'full_name' => $name,
                            'license_number' => $license,
                            'license_state' => $state !== '' ? $state : null,
                            'date_of_birth' => $dob,
                            'is_excluded' => (int)$excluded,
                            'coverage_selections' => $driverCoverageJson,
                            'id' => $subjectId,
                            'insured_id' => $insuredId
                        ]);
                    } else {
                        $q = $pdo->prepare("INSERT INTO drivers (insured_id, full_name, license_number, license_state, date_of_birth, is_excluded, coverage_selections, status, created_by) VALUES (:insured_id, :full_name, :license_number, :license_state, :date_of_birth, :is_excluded, :coverage_selections, 'active', :created_by)");
                        $q->execute([
                            'insured_id' => $insuredId,
                            'full_name' => $name,
                            'license_number' => $license !== '' ? $license : null,
                            'license_state' => $state !== '' ? $state : null,
                            'date_of_birth' => $dob,
                            'is_excluded' => (int)$excluded,
                            'coverage_selections' => $driverCoverageJson,
                            'created_by' => (int)$u['id']
                        ]);
                        $subjectId = (int)$pdo->lastInsertId();
                    }
                    $activeDrivers = $pdo->prepare("SELECT id FROM drivers WHERE insured_id = :insured_id AND status = 'active'");
                    $activeDrivers->execute(['insured_id' => $insuredId]);
                    $linkDriver = $pdo->prepare('INSERT IGNORE INTO policy_drivers (policy_id, driver_id) VALUES (:policy_id, :driver_id)');
                    foreach ($activeDrivers->fetchAll(PDO::FETCH_COLUMN) as $activeDriverId) {
                        $linkDriver->execute(['policy_id' => (int)$policyId, 'driver_id' => (int)$activeDriverId]);
                    }
                    $q = $pdo->prepare('SELECT * FROM drivers WHERE id = :id');
                    $q->execute(['id' => $subjectId]);
                    $after = $q->fetch();
                    $summary = ($before ? 'Reactivated previously removed driver ' : 'Added driver ').$name.' for the selected customer and policy.';
                    $detail = ['driver_before' => $before, 'driver_after' => $after, 'record_action' => $before ? 'reactivated' : 'added'];
                } elseif ($actionType === 'remove') {
                    $subjectId = filter_var($_POST['driver_id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$subjectId || $subjectId < 1) throw new InvalidArgumentException('Select a driver to remove.');
                    $q = $pdo->prepare("SELECT * FROM drivers WHERE id = :id AND insured_id = :insured_id AND status = 'active' FOR UPDATE");
                    $q->execute(['id' => (int)$subjectId, 'insured_id' => $insuredId]);
                    $before = $q->fetch();
                    if (!$before) throw new InvalidArgumentException('The selected driver is no longer active for this customer.');
                    $pdo->prepare("UPDATE drivers SET status = 'inactive' WHERE id = :id AND insured_id = :insured_id")
                        ->execute(['id' => (int)$subjectId, 'insured_id' => $insuredId]);
                    $after = $before;
                    $after['status'] = 'inactive';
                    $summary = 'Removed driver '.$before['full_name'].' from the active roster. The record was archived, not deleted.';
                    $detail = ['driver_before' => $before, 'driver_after' => $after, 'record_action' => 'archived'];
                } else {
                    throw new InvalidArgumentException('Choose Add Driver or Remove Driver.');
                }
            } elseif ($category === 'vehicle') {
                if ($actionType === 'add') {
                    $vehicleType = trim((string)($_POST['vehicle_type'] ?? ''));
                    if (!in_array($vehicleType, Crud::VEHICLE_TYPES, true)) throw new InvalidArgumentException('Select a valid vehicle type.');
                    $valueOnlyVehicle = Crud::isValueOnlyVehicleType($vehicleType);
                    $vin = $valueOnlyVehicle ? '' : strtoupper(trim((string)($_POST['vehicle_vin'] ?? '')));
                    $unit = $valueOnlyVehicle ? '' : trim((string)($_POST['vehicle_unit_number'] ?? ''));
                    $make = $valueOnlyVehicle ? '' : trim((string)($_POST['vehicle_make'] ?? ''));
                    $model = $valueOnlyVehicle ? '' : trim((string)($_POST['vehicle_model'] ?? ''));
                    $year = $valueOnlyVehicle ? '' : trim((string)($_POST['vehicle_model_year'] ?? ''));
                    $rawValue = trim((string)($_POST['vehicle_value_amount'] ?? ''));
                    $value = $rawValue !== '' ? endorsementAmount($rawValue, 'Vehicle value') : null;
                    $vehicleCoverageSelections = $valueOnlyVehicle
                        ? []
                        : CoverageSelection::validate($_POST['vehicle_coverage_selections'] ?? []);
                    $vehicleCoverageJson = json_encode($vehicleCoverageSelections, JSON_THROW_ON_ERROR);
                    if ($valueOnlyVehicle && $value === null) throw new InvalidArgumentException('Enter the vehicle value.');
                    if (!$valueOnlyVehicle && $vin === '') throw new InvalidArgumentException('Enter the vehicle VIN.');
                    if (!$valueOnlyVehicle && $year !== '' && (!ctype_digit($year) || (int)$year < 1900 || (int)$year > 2100)) throw new InvalidArgumentException('Enter a valid vehicle model year.');

                    $existingVehicle = null;
                    if ($vin !== '') {
                        $existingQuery = $pdo->prepare('SELECT * FROM vehicles WHERE vin = :vin LIMIT 1 FOR UPDATE');
                        $existingQuery->execute(['vin' => $vin]);
                        $existingVehicle = $existingQuery->fetch() ?: null;
                    }
                    if ($existingVehicle) {
                        if ((int)$existingVehicle['insured_id'] !== $insuredId) {
                            throw new InvalidArgumentException('This VIN is already registered to another insured customer.');
                        }
                        if ((string)$existingVehicle['status'] === 'active') {
                            throw new InvalidArgumentException('This vehicle is already active for this customer.');
                        }
                        $before = $existingVehicle;
                        $subjectId = (int)$existingVehicle['id'];
                        $q = $pdo->prepare("UPDATE vehicles SET unit_number = :unit_number, vehicle_type = :vehicle_type, make = :make, model = :model, model_year = :model_year, value_amount = :value_amount, coverage_selections = :coverage_selections, status = 'active' WHERE id = :id AND insured_id = :insured_id");
                        $q->execute([
                            'unit_number' => $unit !== '' ? $unit : null,
                            'vehicle_type' => $vehicleType !== '' ? $vehicleType : null,
                            'make' => $make !== '' ? $make : null,
                            'model' => $model !== '' ? $model : null,
                            'model_year' => $year !== '' ? (int)$year : null,
                            'value_amount' => $value,
                            'coverage_selections' => $vehicleCoverageJson,
                            'id' => $subjectId,
                            'insured_id' => $insuredId
                        ]);
                    } else {
                        $q = $pdo->prepare("INSERT INTO vehicles (insured_id, vin, unit_number, vehicle_type, make, model, model_year, value_amount, coverage_selections, status, created_by) VALUES (:insured_id, :vin, :unit_number, :vehicle_type, :make, :model, :model_year, :value_amount, :coverage_selections, 'active', :created_by)");
                        $q->execute([
                            'insured_id' => $insuredId,
                            'vin' => $vin !== '' ? $vin : null,
                            'unit_number' => $unit !== '' ? $unit : null,
                            'vehicle_type' => $vehicleType !== '' ? $vehicleType : null,
                            'make' => $make !== '' ? $make : null,
                            'model' => $model !== '' ? $model : null,
                            'model_year' => $year !== '' ? (int)$year : null,
                            'value_amount' => $value,
                            'coverage_selections' => $vehicleCoverageJson,
                            'created_by' => (int)$u['id']
                        ]);
                        $subjectId = (int)$pdo->lastInsertId();
                    }
                    $activeVehicles = $pdo->prepare("SELECT id FROM vehicles WHERE insured_id = :insured_id AND status = 'active'");
                    $activeVehicles->execute(['insured_id' => $insuredId]);
                    $linkVehicle = $pdo->prepare('INSERT IGNORE INTO policy_vehicles (policy_id, vehicle_id) VALUES (:policy_id, :vehicle_id)');
                    foreach ($activeVehicles->fetchAll(PDO::FETCH_COLUMN) as $activeVehicleId) {
                        $linkVehicle->execute(['policy_id' => (int)$policyId, 'vehicle_id' => (int)$activeVehicleId]);
                    }
                    $q = $pdo->prepare('SELECT * FROM vehicles WHERE id = :id');
                    $q->execute(['id' => $subjectId]);
                    $after = $q->fetch();
                    $summary = ($before ? 'Reactivated previously removed ' : 'Added ').$vehicleType.' vehicle'.($vin !== '' ? ' (VIN '.$vin.')' : ' (value '.$value.')').' for the selected customer and policy.';
                    $detail = ['vehicle_before' => $before, 'vehicle_after' => $after, 'record_action' => $before ? 'reactivated' : 'added'];
                } elseif ($actionType === 'remove' || $actionType === 'value_update') {
                    $subjectId = filter_var($_POST['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$subjectId || $subjectId < 1) throw new InvalidArgumentException('Select a vehicle.');
                    $q = $pdo->prepare("SELECT * FROM vehicles WHERE id = :id AND insured_id = :insured_id AND status = 'active' FOR UPDATE");
                    $q->execute(['id' => (int)$subjectId, 'insured_id' => $insuredId]);
                    $before = $q->fetch();
                    if (!$before) throw new InvalidArgumentException('The selected vehicle is no longer active for this customer.');
                    if ($actionType === 'remove') {
                        $pdo->prepare("UPDATE vehicles SET status = 'inactive' WHERE id = :id AND insured_id = :insured_id")
                            ->execute(['id' => (int)$subjectId, 'insured_id' => $insuredId]);
                        $after = $before;
                        $after['status'] = 'inactive';
                        $summary = 'Removed vehicle '.$before['vin'].' from the active roster. The record was archived, not deleted.';
                        $detail = ['vehicle_before' => $before, 'vehicle_after' => $after, 'record_action' => 'archived'];
                    } else {
                        $newValue = endorsementAmount($_POST['vehicle_new_value'] ?? '', 'Vehicle value');
                        $pdo->prepare('UPDATE vehicles SET value_amount = :value WHERE id = :id AND insured_id = :insured_id')
                            ->execute(['value' => $newValue, 'id' => (int)$subjectId, 'insured_id' => $insuredId]);
                        $after = $before;
                        $after['value_amount'] = $newValue;
                        $summary = 'Updated vehicle '.$before['vin'].' value from '.(string)($before['value_amount'] ?? 'not set').' to '.$newValue.'.';
                        $detail = ['vehicle_before' => $before, 'vehicle_after' => $after, 'field' => 'value_amount'];
                    }
                } else {
                    throw new InvalidArgumentException('Choose Add, Remove or Update Vehicle Value.');
                }
            } elseif ($category === 'policy') {
                $coverageData = [];
                if (!empty($policy['coverage_data'])) {
                    $decoded = json_decode((string)$policy['coverage_data'], true);
                    if (is_array($decoded)) $coverageData = $decoded;
                }
                $coverageDataBefore = $coverageData;

                if ($actionType === 'amount_update') {
                    $amountLabels = [
                        'written_premium'=>'Written Premium',
                        'estimated_fee'=>'Estimated Fee',
                        'estimated_tax'=>'Estimated Tax',
                        'total_premium'=>'Total Premium'
                    ];
                    $submittedAmounts = $_POST['policy_amounts'] ?? [];
                    if (!is_array($submittedAmounts)) throw new InvalidArgumentException('Enter valid policy amount fields.');

                    $amountChanges = [];
                    $amountUpdates = [];
                    foreach ($amountLabels as $field => $label) {
                        $rawAmount = trim((string)($submittedAmounts[$field] ?? ''));
                        if ($rawAmount === '') continue;
                        $newValue = endorsementAmount($rawAmount, $label);
                        $oldValue = $policy[$field] ?? null;
                        if ($oldValue !== null && (string)$oldValue === $newValue) continue;
                        $amountUpdates[$field] = $newValue;
                        $amountChanges[$field] = ['label'=>$label,'before'=>$oldValue,'after'=>$newValue];
                    }
                    if (!$amountUpdates) throw new InvalidArgumentException('Enter at least one new policy amount. Leave other fields blank to keep their current values.');

                    $setParts = [];
                    $params = ['id'=>(int)$policyId,'insured_id'=>$insuredId];
                    foreach ($amountUpdates as $field => $value) {
                        $param = 'amount_'.$field;
                        $setParts[] = $field.' = :'.$param;
                        $params[$param] = $value;
                    }
                    $pdo->prepare('UPDATE policies SET '.implode(', ',$setParts).' WHERE id = :id AND insured_id = :insured_id')->execute($params);

                    $summaryParts = [];
                    foreach ($amountChanges as $change) {
                        $summaryParts[] = $change['label'].' from '.(string)($change['before'] ?? 'not set').' to '.$change['after'];
                    }
                    $summary = 'Updated policy amounts on Policy Record #'.(int)$policy['id'].': '.implode('; ',$summaryParts).'.';
                    $subjectType = 'policy';
                    $subjectId = (int)$policyId;
                    $before = ['amount_changes'=>array_map(static fn($change) => ['label'=>$change['label'],'value'=>$change['before']],$amountChanges)];
                    $after = ['amount_changes'=>array_map(static fn($change) => ['label'=>$change['label'],'value'=>$change['after']],$amountChanges)];
                    $detail = ['amount_changes'=>$amountChanges];
                } elseif ($actionType === 'coverage_add') {
                    $coverageKey = (string)($_POST['coverage_type'] ?? '');
                    if (!isset($addableCoverageTypes[$coverageKey])) throw new InvalidArgumentException('Select one of the four supported coverages to add.');
                    $types = is_array($coverageData['insurance_types'] ?? null) ? array_values(array_map('strval',$coverageData['insurance_types'])) : [];
                    if (in_array($coverageKey,$types,true)) throw new InvalidArgumentException('This coverage is already included in the policy.');

                    $before = [
                        'insurance_types'=>$types,
                        'coverage'=>$coverageData[$coverageKey] ?? null,
                        'combined_single_limit'=>$coverageData['combined_single_limit'] ?? null,
                        'policy_dates'=>[
                            'effective_date'=>$coverageData[$coverageKey]['effective_date'] ?? null,
                            'expiration_date'=>$coverageData[$coverageKey]['expiration_date'] ?? null
                        ],
                        'coverage_data_snapshot'=>$coverageDataBefore
                    ];
                    if ($coverageKey === 'commercial_general_liability') {
                        $details = is_array($coverageData[$coverageKey] ?? null) ? $coverageData[$coverageKey] : [];
                        $policyNumber = trim((string)($_POST['coverage_add_cgl_policy_number'] ?? ''));
                        if ($policyNumber !== '') $details['policy_number'] = mb_substr($policyNumber,0,100);
                        foreach (['effective_date'=>'Policy Start Date','expiration_date'=>'Policy End Date'] as $field=>$label) {
                            $rawDate = trim((string)($_POST['coverage_add_cgl_'.$field] ?? ''));
                            if ($rawDate !== '') $details[$field] = endorsementDate($rawDate,'Commercial General Liability '.$label);
                        }
                        $limitFields = [
                            'each_occurrence'=>'Each Occurrence',
                            'damage_to_rented_premises'=>'Damage to Rented Premises',
                            'medical_expense'=>'Medical Expense (Any One Person)',
                            'personal_advertising_injury'=>'Personal & Advertising Injury',
                            'general_aggregate'=>'General Aggregate',
                            'products_completed_operations_aggregate'=>'Products - Completed Operations Aggregate'
                        ];
                        if (!is_array($details['limits'] ?? null)) $details['limits'] = [];
                        foreach ($limitFields as $field=>$label) {
                            $rawAmount = trim((string)($_POST['coverage_add_cgl_limits'][$field] ?? ''));
                            if ($rawAmount !== '') $details['limits'][$field] = endorsementAmount($rawAmount,'Commercial General Liability — '.$label);
                        }
                        $coverageData[$coverageKey] = $details;
                    } elseif ($coverageKey === 'automobile_liability') {
                        $details = is_array($coverageData[$coverageKey] ?? null) ? $coverageData[$coverageKey] : [];
                        $policyNumber = trim((string)($_POST['coverage_add_auto_policy_number'] ?? ''));
                        if ($policyNumber !== '') $details['policy_number'] = mb_substr($policyNumber,0,100);
                        foreach (['effective_date'=>'Policy Start Date','expiration_date'=>'Policy End Date'] as $field=>$label) {
                            $rawDate = trim((string)($_POST['coverage_add_auto_'.$field] ?? ''));
                            if ($rawDate !== '') $details[$field] = endorsementDate($rawDate,'Automobile Liability '.$label);
                        }
                        $coverageData[$coverageKey] = $details;
                        $rawLimit = trim((string)($_POST['coverage_add_auto_combined_single_limit'] ?? ''));
                        if ($rawLimit !== '') $coverageData['combined_single_limit'] = endorsementAmount($rawLimit,'Automobile Liability — Combined Single Limit');
                    } else {
                        $details = is_array($coverageData[$coverageKey] ?? null) ? $coverageData[$coverageKey] : [];
                        $prefix = $coverageKey === 'physical_damage' ? 'coverage_add_physical_damage_' : 'coverage_add_motor_truck_cargo_';
                        $coverageLabel = $coverageTypes[$coverageKey];
                        $policyNumber = trim((string)($_POST[$prefix.'policy_number'] ?? ''));
                        if ($policyNumber !== '') $details['policy_number'] = mb_substr($policyNumber,0,100);
                        foreach (['effective_date'=>'Policy Start Date','expiration_date'=>'Policy End Date'] as $field=>$label) {
                            $rawDate = trim((string)($_POST[$prefix.$field] ?? ''));
                            if ($rawDate !== '') $details[$field] = endorsementDate($rawDate,$coverageLabel.' '.$label);
                        }
                        $rawAmount = trim((string)($_POST[$prefix.'amount'] ?? ''));
                        if ($rawAmount !== '') $details['amount'] = endorsementAmount($rawAmount,$coverageLabel.' Amount / Limit');
                        $description = trim((string)($_POST[$prefix.'description'] ?? ''));
                        if ($description !== '') $details['description'] = mb_substr($description,0,250);
                        $coverageData[$coverageKey] = $details;
                    }

                    $types[] = $coverageKey;
                    if (!is_array($coverageData['insurance_carriers'] ?? null)) $coverageData['insurance_carriers'] = [];
                    $coverageData['insurance_carriers'][$coverageKey] = 'A';
                    $coverageData['insurance_types'] = $types;
                    $coverageData['types_of_insurance_summary'] = implode(', ',array_map(static fn($t) => $coverageTypes[$t] ?? $t,$types));

                    $setParts = ['coverage_data = :data'];
                    $params = ['data'=>json_encode($coverageData,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'id'=>(int)$policyId,'insured_id'=>$insuredId];
                    $pdo->prepare('UPDATE policies SET coverage_data = :data WHERE id = :id AND insured_id = :insured_id')->execute($params);

                    $after = [
                        'insurance_types'=>$types,
                        'coverage'=>$coverageData[$coverageKey] ?? null,
                        'combined_single_limit'=>$coverageData['combined_single_limit'] ?? null,
                        'policy_dates'=>[
                            'effective_date'=>$coverageData[$coverageKey]['effective_date'] ?? null,
                            'expiration_date'=>$coverageData[$coverageKey]['expiration_date'] ?? null
                        ],
                        'insurance_carrier'=>'A',
                        'coverage_data_snapshot'=>$coverageData
                    ];
                    $summary = 'Added '.$coverageTypes[$coverageKey].' coverage to Policy Record #'.(int)$policy['id'].' with the submitted dates and limit details.';
                    $subjectType = 'policy';
                    $subjectId = (int)$policyId;
                    $detail = ['before'=>$before,'after'=>$after];
                } elseif ($actionType === 'coverage_remove') {
                    $coverageKey = (string)($_POST['coverage_type'] ?? '');
                    if (!isset($coverageTypes[$coverageKey])) throw new InvalidArgumentException('Select a valid coverage type.');
                    $types = is_array($coverageData['insurance_types'] ?? null) ? array_values(array_map('strval',$coverageData['insurance_types'])) : [];
                    if (!in_array($coverageKey,$types,true)) throw new InvalidArgumentException('This coverage is not currently selected on the policy.');
                    $before = ['insurance_types'=>$types,'coverage'=>$coverageData[$coverageKey] ?? null,'insurance_carrier'=>$coverageData['insurance_carriers'][$coverageKey] ?? null,'coverage_data_snapshot'=>$coverageDataBefore];
                    $types = array_values(array_diff($types,[$coverageKey]));
                    if (!is_array($coverageData['insurance_carriers'] ?? null)) $coverageData['insurance_carriers'] = [];
                    if (!is_array($coverageData['coverage_options'] ?? null)) $coverageData['coverage_options'] = [];
                    unset($coverageData['insurance_carriers'][$coverageKey],$coverageData['coverage_options'][$coverageKey]);
                    if (in_array($coverageKey,['commercial_general_liability','physical_damage','motor_truck_cargo'],true)) unset($coverageData[$coverageKey]);
                    if ($coverageKey === 'automobile_liability') unset($coverageData['combined_single_limit']);
                    $coverageData['insurance_types'] = $types;
                    $coverageData['types_of_insurance_summary'] = implode(', ',array_map(static fn($t) => $coverageTypes[$t] ?? $t,$types));
                    $pdo->prepare('UPDATE policies SET coverage_data = :data WHERE id = :id AND insured_id = :insured_id')
                        ->execute(['data'=>json_encode($coverageData,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'id'=>(int)$policyId,'insured_id'=>$insuredId]);
                    $after = ['insurance_types'=>$types,'coverage'=>$coverageData[$coverageKey] ?? null,'insurance_carrier'=>$coverageData['insurance_carriers'][$coverageKey] ?? null,'coverage_data_snapshot'=>$coverageData];
                    $summary = 'Removed '.$coverageTypes[$coverageKey].' coverage from Policy Record #'.(int)$policy['id'].'.';
                    $subjectType = 'policy';
                    $subjectId = (int)$policyId;
                    $detail = ['before'=>$before,'after'=>$after];
                } elseif ($actionType === 'coverage_amount_update') {
                    $coverageKey = (string)($_POST['coverage_type'] ?? '');
                    $types = is_array($coverageData['insurance_types'] ?? null) ? array_values(array_map('strval',$coverageData['insurance_types'])) : [];
                    $fieldLabels = [
                        'commercial_general_liability'=>[
                            'each_occurrence'=>'Each Occurrence',
                            'damage_to_rented_premises'=>'Damage to Rented Premises',
                            'medical_expense'=>'Medical Expense (Any One Person)',
                            'personal_advertising_injury'=>'Personal & Advertising Injury',
                            'general_aggregate'=>'General Aggregate',
                            'products_completed_operations_aggregate'=>'Products - Completed Operations Aggregate'
                        ],
                        'automobile_liability'=>['combined_single_limit'=>'Combined Single Limit'],
                        'physical_damage'=>['description'=>'Physical Damage Description'],
                        'motor_truck_cargo'=>['description'=>'Motor Truck Cargo Description'],
                        'umbrella_liability'=>['deductible_retention_amount'=>'Deductible / Retention Amount'],
                        'excess_liability'=>['deductible_retention_amount'=>'Deductible / Retention Amount']
                    ];
                    if (!isset($coverageTypes[$coverageKey]) || !isset($fieldLabels[$coverageKey]) || !in_array($coverageKey,$types,true)) {
                        throw new InvalidArgumentException('Select a coverage currently included in this policy.');
                    }
                    $submittedAmounts = $_POST['coverage_amounts'] ?? [];
                    if (!is_array($submittedAmounts)) throw new InvalidArgumentException('Enter valid coverage amount fields.');

                    $amountChanges = [];
                    foreach ($fieldLabels[$coverageKey] as $field=>$label) {
                        $rawValue = trim((string)($submittedAmounts[$field] ?? ''));
                        if ($rawValue === '') continue;
                        $isDescriptionField = $field === 'description'
                            && in_array($coverageKey,['physical_damage','motor_truck_cargo'],true);
                        $newValue = $isDescriptionField
                            ? mb_substr($rawValue,0,250)
                            : endorsementAmount($rawValue,$label);
                        if ($coverageKey === 'commercial_general_liability') {
                            if (!is_array($coverageData[$coverageKey] ?? null)) $coverageData[$coverageKey] = [];
                            if (!is_array($coverageData[$coverageKey]['limits'] ?? null)) $coverageData[$coverageKey]['limits'] = [];
                            $oldValue = $coverageData[$coverageKey]['limits'][$field] ?? null;
                            $coverageData[$coverageKey]['limits'][$field] = $newValue;
                        } elseif ($field === 'combined_single_limit' || $field === 'deductible_retention_amount') {
                            $oldValue = $coverageData[$field] ?? null;
                            $coverageData[$field] = $newValue;
                        } else {
                            if (!is_array($coverageData[$coverageKey] ?? null)) $coverageData[$coverageKey] = [];
                            $targetField = $isDescriptionField ? 'description' : 'amount';
                            $oldValue = $coverageData[$coverageKey][$targetField] ?? null;
                            $coverageData[$coverageKey][$targetField] = $newValue;
                        }
                        if ($oldValue !== null && (string)$oldValue === $newValue) continue;
                        $amountChanges[$field] = ['label'=>$label,'before'=>$oldValue,'after'=>$newValue];
                    }
                    if (!$amountChanges) throw new InvalidArgumentException('Enter at least one new amount or description for the selected coverage. Leave the field blank to keep its current value.');

                    $pdo->prepare('UPDATE policies SET coverage_data = :data WHERE id = :id AND insured_id = :insured_id')
                        ->execute(['data'=>json_encode($coverageData,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'id'=>(int)$policyId,'insured_id'=>$insuredId]);
                    $summaryParts = [];
                    foreach ($amountChanges as $change) $summaryParts[] = $change['label'].' from '.(string)($change['before'] ?? 'not set').' to '.$change['after'];
                    $changeNoun = isset($amountChanges['description']) ? 'description' : 'amounts';
                    $summary = 'Updated '.$coverageTypes[$coverageKey].' '.$changeNoun.' on Policy Record #'.(int)$policy['id'].': '.implode('; ',$summaryParts).'.';
                    $subjectType = 'policy';
                    $subjectId = (int)$policyId;
                    $before = ['amount_changes'=>array_map(static fn($change) => ['label'=>$change['label'],'value'=>$change['before']],$amountChanges),'coverage_data_snapshot'=>$coverageDataBefore];
                    $after = ['amount_changes'=>array_map(static fn($change) => ['label'=>$change['label'],'value'=>$change['after']],$amountChanges),'coverage_data_snapshot'=>$coverageData];
                    $detail = ['amount_changes'=>$amountChanges];
                } else {
                    throw new InvalidArgumentException('Choose a valid policy endorsement action.');
                }
            } else {
                throw new InvalidArgumentException('Choose Driver, Vehicle or Policy.');
            }

            $number = 'END-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(3)));
            $recipient = trim((string)($customer['email'] ?? ''));
            if ($recipient === '') {
                $q = $pdo->prepare("SELECT email FROM users WHERE insured_id = :insured_id AND role = 'customer' AND is_active = 1 ORDER BY id DESC LIMIT 1");
                $q->execute(['insured_id'=>$insuredId]);
                $recipient = trim((string)($q->fetchColumn() ?: ''));
            }
            $changes = [
                'summary'=>$summary,
                'before'=>$before,
                'after'=>$after,
                'detail'=>$detail,
                'customer'=>['id'=>$insuredId,'name'=>$customer['legal_name'],'dot_number'=>$customer['dot_number']],
                'policy'=>['id'=>(int)$policy['id'],'record_label'=>'Policy Record #'.(int)$policy['id']]
            ];
            $q = $pdo->prepare("INSERT INTO endorsements (endorsement_number, insured_id, policy_id, category, action_type, subject_type, subject_record_id, summary, changes_json, status, actor_user_id, actor_role, email_to, email_status) VALUES (:number,:insured_id,:policy_id,:category,:action_type,:subject_type,:subject_id,:summary,:changes,:status,:actor_id,:actor_role,:email_to,:email_status)");
            $q->execute([
                'number'=>$number,'insured_id'=>$insuredId,'policy_id'=>(int)$policyId,
                'category'=>$category,'action_type'=>$actionType,'subject_type'=>$subjectType,
                'subject_id'=>$subjectId,'summary'=>$summary,
                'changes'=>json_encode($changes,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                'status'=>$endorsementStatus,
                'actor_id'=>(int)$u['id'],'actor_role'=>(string)$u['role'],
                'email_to'=>$recipient !== '' ? $recipient : null,
                'email_status'=>$recipient !== '' ? 'pending' : 'no_email'
            ]);
            $endorsementId = (int)$pdo->lastInsertId();
            audit('endorsement','endorsements',$endorsementId,$number.' · '.$summary);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }

        $emailDetails = [];
        if ($category === 'driver' && $actionType === 'add') {
            $emailDetails = [
                'Driver Name: '.(string)($name ?? ''),
                'License Number: '.(string)($license ?? 'Not provided'),
                'License State: '.(string)($state ?? 'Not provided'),
                'Date of Birth: '.(string)($dob ?? 'Not provided'),
                'Excluded: '.((string)($excluded ?? '0') === '1' ? 'Yes' : 'No')
            ];
        } elseif ($category === 'vehicle' && $actionType === 'add') {
            $emailDetails = [
                'VIN: '.(string)($vin ?? ''),
                'Unit Number: '.(string)($unit ?? 'Not provided'),
                'Vehicle Type: '.(string)($vehicleType ?? 'Not provided'),
                'Make / Model: '.trim((string)($make ?? '').' '.(string)($model ?? '')),
                'Model Year: '.(string)($year ?? 'Not provided'),
                'Vehicle Value: '.(string)($value ?? 'Not provided')
            ];
        }

        $emailStatus = $recipient === '' ? 'no_email' : 'failed';
        $emailError = $recipient === '' ? 'No customer email address is stored for this insured.' : null;
        if ($recipient !== '' && filter_var($recipient,FILTER_VALIDATE_EMAIL)) {
            try {
                // Endorsement notifications use their own mailbox and App Password.
                // Keep this separate from config/mail.php, which is used for certificates.
                $mailConfig = configFile('endorsement-mail');
                $smtpHost = trim((string)($mailConfig['smtp_host'] ?? 'smtp.gmail.com'));
                $smtpUsername = trim((string)($mailConfig['smtp_username'] ?? ''));
                $smtpPassword = preg_replace('/\s+/', '', (string)($mailConfig['smtp_password'] ?? '')) ?? '';
                $smtpPort = (int)($mailConfig['smtp_port'] ?? 587);
                $smtpEncryption = strtolower(trim((string)($mailConfig['smtp_encryption'] ?? 'tls')));
                $from = trim((string)($mailConfig['from_email'] ?? $smtpUsername));
                $fromName = str_replace(["\r","\n"],'',(string)($mailConfig['from_name'] ?? 'ACE Insurance'));

                if ($smtpHost === '' || !filter_var($smtpUsername,FILTER_VALIDATE_EMAIL) || $smtpPassword === '') {
                    throw new RuntimeException('Configure the Endorsement mailbox SMTP username and App Password in config/endorsement-mail.php.');
                }
                if (!filter_var($from,FILTER_VALIDATE_EMAIL) || strcasecmp($from,$smtpUsername) !== 0) {
                    throw new RuntimeException('The Endorsement sender address must match the authenticated mailbox in config/endorsement-mail.php.');
                }
                if ($smtpPort < 1 || $smtpPort > 65535 || !in_array($smtpEncryption,['tls','ssl'],true)) {
                    throw new RuntimeException('Use valid Endorsement SMTP settings (587/TLS or 465/SSL).');
                }
                if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
                    throw new RuntimeException('PHPMailer is not installed. Run composer install --no-dev --optimize-autoloader.');
                }

                $subject = 'Policy Endorsement Processed - '.$number;
                $escapeEmail = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $categoryLabel = ucwords(str_replace(['_', '-'], ' ', $category));
                $actionLabel = ucwords(str_replace(['_', '-'], ' ', $actionType));
                $changeTypeLabel = trim($categoryLabel.' · '.$actionLabel, " ·");
                $customerName = (string)($customer['legal_name'] ?? 'Customer');
                $policyNumber = 'Policy Record #'.(int)$policy['id'];
                $dotNumber = trim((string)($customer['dot_number'] ?? ''));

                // Plain-text fallback is retained for email clients that do not render HTML.
                $body = "Hello ".$customerName.",\n\nYour policy endorsement has been processed successfully.\n\n"
                    ."ENDORSEMENT DETAILS\n"
                    ."Endorsement Number: ".$number."\n"
                    ."Policy Record: ".$policyNumber."\n"
                    ."Customer: ".$customerName."\n"
                    .($dotNumber !== '' ? "DOT Number: ".$dotNumber."\n" : '')
                    ."Change Type: ".$changeTypeLabel."\n\n"
                    ."CHANGE SUMMARY\n".$summary."\n\n"
                    .($emailDetails ? "ADDITIONAL CHANGE DETAILS\n".implode("\n",$emailDetails)."\n\n" : '')
                    ."Please retain this email for your records. Contact your insurance agency if you have any questions.\n\n"
                    ."Regards,\n".$fromName."\nACE Insurance";

                $metaRows = [
                    'Endorsement Number' => $number,
                    'Policy Record' => $policyNumber,
                    'Customer' => $customerName,
                    'Change Type' => $changeTypeLabel
                ];
                if ($dotNumber !== '') $metaRows['DOT Number'] = $dotNumber;

                $metaRowsHtml = '';
                foreach ($metaRows as $label => $value) {
                    $metaRowsHtml .= '<tr>'
                        .'<td style="width:38%;padding:10px 12px;border-bottom:1px solid #e8edf4;color:#718198;font-size:12px;font-weight:700;">'.$escapeEmail((string)$label).'</td>'
                        .'<td style="padding:10px 12px;border-bottom:1px solid #e8edf4;color:#253956;font-size:13px;font-weight:700;line-height:1.5;">'.$escapeEmail((string)$value).'</td>'
                        .'</tr>';
                }

                $detailRowsHtml = '';
                foreach ($emailDetails as $detailLine) {
                    $separator = strpos((string)$detailLine, ':');
                    if ($separator !== false) {
                        $detailLabel = trim(substr((string)$detailLine, 0, $separator));
                        $detailValue = trim(substr((string)$detailLine, $separator + 1));
                    } else {
                        $detailLabel = 'Detail';
                        $detailValue = (string)$detailLine;
                    }
                    $detailRowsHtml .= '<tr>'
                        .'<td style="width:38%;padding:9px 12px;border-bottom:1px solid #e8edf4;color:#718198;font-size:12px;font-weight:700;">'.$escapeEmail($detailLabel).'</td>'
                        .'<td style="padding:9px 12px;border-bottom:1px solid #e8edf4;color:#253956;font-size:13px;line-height:1.5;">'.$escapeEmail($detailValue).'</td>'
                        .'</tr>';
                }

                $additionalDetailsHtml = $detailRowsHtml !== ''
                    ? '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:0 0 22px;border:1px solid #e3eaf3;border-radius:10px;background:#ffffff;">'
                        .'<tr><td colspan="2" style="padding:14px 12px 6px;color:#718198;font-size:10px;font-weight:800;letter-spacing:1.2px;">ADDITIONAL CHANGE DETAILS</td></tr>'
                        .$detailRowsHtml
                        .'</table>'
                    : '';

                $html = '<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
                    .'<body style="margin:0;padding:24px 10px;background:#f2f5fa;font-family:Arial,Helvetica,sans-serif;color:#26364d;">'
                    .'<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">Your ACE Insurance policy endorsement has been processed successfully.</div>'
                    .'<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;">'
                    .'<tr><td align="center" style="padding:0 8px;">'
                    .'<table role="presentation" cellpadding="0" cellspacing="0" width="640" style="width:100%;max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #e1e8f1;border-radius:14px;overflow:hidden;">'
                    .'<tr><td style="padding:25px 30px;background:#122747;color:#ffffff;">'
                    .'<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
                    .'<td style="width:46px;height:46px;border-radius:12px;background:#ffffff;color:#1d5fe8;text-align:center;vertical-align:middle;font-size:25px;font-weight:800;">A</td>'
                    .'<td style="padding-left:12px;"><div style="font-size:19px;line-height:1.2;font-weight:800;letter-spacing:1px;">ACE INSURANCE</div><div style="margin-top:4px;color:#c6d5ea;font-size:10px;letter-spacing:2px;">POLICY SERVICES</div></td>'
                    .'</tr></table></td></tr>'
                    .'<tr><td style="padding:30px;">'
                    .'<div style="color:#1d5fe8;font-size:10px;font-weight:800;letter-spacing:1.6px;">POLICY ENDORSEMENT</div>'
                    .'<h1 style="margin:8px 0 12px;color:#172b49;font-size:24px;line-height:1.3;">Endorsement processed</h1>'
                    .'<p style="margin:0 0 20px;color:#52637a;font-size:14px;line-height:1.7;">Hello <strong style="color:#1b2e4c;">'.$escapeEmail($customerName).'</strong>, your policy endorsement has been processed successfully.</p>'
                    .'<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:0 0 22px;border:1px solid #bfe8d1;border-radius:10px;background:#effaf4;">'
                    .'<tr><td style="width:48px;padding:14px 0 14px 16px;color:#16834a;font-size:24px;font-weight:800;vertical-align:middle;">&#10003;</td>'
                    .'<td style="padding:14px 16px 14px 8px;"><div style="color:#176b40;font-size:14px;font-weight:800;">Successfully processed</div><div style="margin-top:4px;color:#47745b;font-size:12px;line-height:1.5;">Your endorsement confirmation is ready for your records.</div></td></tr></table>'
                    .'<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:0 0 22px;border:1px solid #e3eaf3;border-radius:10px;background:#f8fafd;">'
                    .'<tr><td colspan="2" style="padding:15px 12px 5px;color:#718198;font-size:10px;font-weight:800;letter-spacing:1.2px;">ENDORSEMENT OVERVIEW</td></tr>'
                    .$metaRowsHtml
                    .'</table>'
                    .'<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:0 0 22px;border:1px solid #dce7fb;border-left:4px solid #1d5fe8;border-radius:10px;background:#f7faff;">'
                    .'<tr><td style="padding:16px 18px;">'
                    .'<div style="margin-bottom:9px;color:#1d5fe8;font-size:10px;font-weight:800;letter-spacing:1.2px;">CHANGE SUMMARY</div>'
                    .'<div style="color:#293d5a;font-size:13px;line-height:1.75;">'.nl2br($escapeEmail($summary), false).'</div>'
                    .'</td></tr></table>'
                    .$additionalDetailsHtml
                    .'<p style="margin:0 0 7px;color:#52637a;font-size:13px;line-height:1.7;">Please retain this email for your records. Contact your insurance agency if you have any questions about this change.</p>'
                    .'<p style="margin:18px 0 0;color:#52637a;font-size:13px;">Best regards,</p>'
                    .'<p style="margin:4px 0 0;color:#172b49;font-size:14px;font-weight:800;">'.$escapeEmail($fromName !== '' ? $fromName : 'ACE Insurance').'</p>'
                    .'<p style="margin:4px 0 0;color:#52637a;font-size:12px;">ACE Insurance</p>'
                    .'</td></tr>'
                    .'<tr><td style="padding:15px 30px;background:#f8fafd;border-top:1px solid #e8edf4;color:#8794a7;font-size:10px;line-height:1.6;">This is an automated policy endorsement notification from ACE Insurance. Please keep it for your records.</td></tr>'
                    .'</table></td></tr></table></body></html>';

                $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
                $mailer->isSMTP();
                $mailer->Host = $smtpHost;
                $mailer->SMTPAuth = true;
                $mailer->Username = $smtpUsername;
                $mailer->Password = $smtpPassword;
                $mailer->SMTPSecure = $smtpEncryption === 'ssl'
                    ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                    : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                $mailer->Port = $smtpPort;
                $mailer->Timeout = max(10,min(60,(int)($mailConfig['smtp_timeout'] ?? 20)));
                $mailer->SMTPDebug = 0;
                $mailer->CharSet = 'UTF-8';
                $mailer->setFrom($from,$fromName !== '' ? $fromName : 'ACE Insurance');
                $mailer->addAddress($recipient);
                $mailer->isHTML(true);
                $mailer->Subject = $subject;
                $mailer->Body = $html;
                $mailer->AltBody = $body;

                if ($mailer->send()) {
                    $emailStatus = 'sent';
                    $emailError = null;
                } else {
                    $emailStatus = 'failed';
                    $emailError = 'Google Workspace SMTP did not accept the endorsement email. Check config/endorsement-mail.php.';
                }
            } catch (Throwable $mailException) {
                $emailStatus = 'failed';
                // Do not log or store SMTP credentials. PHPMailer SMTP debug is disabled.
                $emailError = mb_substr($mailException->getMessage(),0,500);
                error_log('Endorsement SMTP delivery failed: '.$mailException->getMessage());
            }
        } elseif ($recipient !== '') {
            $emailStatus = 'failed';
            $emailError = 'The customer email address saved in the database is invalid.';
        }

        db()->prepare('UPDATE endorsements SET email_status=:status,email_error=:error,email_sent_at=:sent_at WHERE id=:id')
            ->execute([
                'status'=>$emailStatus,
                'error'=>$emailError,
                'sent_at'=>$emailStatus === 'sent' ? gmdate('Y-m-d H:i:s') : null,
                'id'=>$endorsementId
            ]);
        flash('success','Endorsement '.$number.' processed. Email status: '.str_replace('_',' ',$emailStatus).($emailError ? ' — '.$emailError : ''));
        redirect('/agency/endorsements.php');
    } catch (Throwable $exception) {
        error_log('Endorsement processing failed: '.$exception->getMessage());
        $error = $exception->getMessage();
    }
}

$endorsementRows = [];
$staffOptions = [];
$staffFilterRaw = filter_var($_GET['staff_id'] ?? 0, FILTER_VALIDATE_INT);
$staffFilter = ($staffFilterRaw !== false && $staffFilterRaw !== null && $staffFilterRaw > 0) ? (int)$staffFilterRaw : 0;
$endorsementSearch = trim((string)($_GET['q'] ?? ''));

if ($pageMode === 'list') {
    // Keep inactive accounts available so past endorsements remain filterable.
    $staffOptions = db()->query(
        "SELECT id, full_name, role
         FROM users
         WHERE role IN ('admin','staff')
         ORDER BY CASE WHEN role = 'admin' THEN 0 ELSE 1 END, full_name"
    )->fetchAll();

    $staffOptionIds = array_map(static fn(array $staff): int => (int)$staff['id'], $staffOptions);
    if ($staffFilter > 0 && !in_array($staffFilter, $staffOptionIds, true)) {
        $staffFilter = 0;
    }

    $listSql = 'SELECT e.*, i.legal_name, i.dot_number, p.id AS linked_policy_id, u.full_name AS actor_name
                FROM endorsements e
                INNER JOIN insureds i ON i.id=e.insured_id
                LEFT JOIN policies p ON p.id=e.policy_id
                LEFT JOIN users u ON u.id=e.actor_user_id';
    $listParams = [];
    $listConditions = [];
    if ($staffFilter > 0) {
        $listConditions[] = 'e.actor_user_id = :actor_id';
        $listParams['actor_id'] = $staffFilter;
    }
    if ($endorsementSearch !== '') {
        $listConditions[] = '(e.endorsement_number LIKE :search_number OR i.legal_name LIKE :search_customer OR i.dot_number LIKE :search_dot OR CAST(e.policy_id AS CHAR) LIKE :search_policy OR e.category LIKE :search_category OR e.summary LIKE :search_summary OR u.full_name LIKE :search_staff OR e.changes_json LIKE :search_changes)';
        $searchLike = '%' . $endorsementSearch . '%';
        foreach (['search_number','search_customer','search_dot','search_policy','search_category','search_summary','search_staff','search_changes'] as $parameter) {
            $listParams[$parameter] = $searchLike;
        }
    }
    if ($listConditions) {
        $listSql .= ' WHERE ' . implode(' AND ', $listConditions);
    }
    $listSql .= ' ORDER BY e.id DESC';

    $listQuery = db()->prepare($listSql);
    $listQuery->execute($listParams);
    $endorsementRows = $listQuery->fetchAll();
}
$formatAmount = static function($v): string {
    return $v === null || $v === '' || !is_numeric($v) ? '—' : '$'.number_format((float)$v,2,'.',',');
};
$categoryLabels = ['driver'=>'Driver','vehicle'=>'Vehicle','policy'=>'Policy'];
$selectedCategory = (string)($form['category'] ?? 'driver');
$selectedAction = (string)($form['action_type'] ?? '');
$driverCoverageSelectedKeys = CoverageSelection::normalize(array_key_exists('driver_coverage_selections_present', $form) ? ($form['driver_coverage_selections'] ?? []) : $defaultEndorsementCoverageKeys);
$vehicleCoverageSelectedKeys = CoverageSelection::normalize(array_key_exists('vehicle_coverage_selections_present', $form) ? ($form['vehicle_coverage_selections'] ?? []) : $defaultEndorsementCoverageKeys);
$selectedPolicyId = (int)($selectedPolicy['id'] ?? 0);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Endorsement Management</title>
<link rel="stylesheet" href="<?=e(appUrl('/assets/app.css?v=20261230-1'))?>">
<script src="<?=e(appUrl('/assets/amount-format.js'))?>" defer></script>
<script src="<?=e(appUrl('/assets/us-date-format.js'))?>" defer></script>
</head>
<body>
<header class="topbar">
  <div><strong>ACE Insurance</strong><span>Agency Portal</span></div>
  <div><?=e($u['full_name'])?> · <?=e($u['role'])?> <a class="btn light small-btn" href="<?=e(appUrl('/agency/change-password.php'))?>">Change Password</a><a class="btn light small-btn" href="<?=e(appUrl('/logout.php'))?>">Logout</a></div>
</header>
<div class="layout">
  <aside class="sidebar">
    <a href="<?=e(appUrl('/agency/index.php'))?>">Dashboard</a>
    <a href="<?=e(appUrl('/agency/finance.php'))?>">Finance Billing Manage</a>
    <a href="<?=e(appUrl('/agency/claims.php'))?>">Claims Management</a>
    <?php foreach(['insureds'=>'Insured Customers','vehicles'=>'Vehicles','policies'=>'Policies','drivers'=>'Drivers'] as $k=>$label):?>
      <a href="<?=e(appUrl('/agency/crud.php?entity='.$k))?>"><?=e($label)?></a>
    <?php endforeach;?>
    <a href="<?=e(appUrl('/agency/endorsements.php'))?>" class="selected">Endorsements</a>
    
    <?php if($u['role']==='admin'):?>
      <a href="<?=e(appUrl('/agency/own-company.php'))?>">Own Company</a>
      <a href="<?=e(appUrl('/agency/staff.php'))?>">Staff Accounts</a>
      <a href="<?=e(appUrl('/agency/audit-logs.php'))?>">Activity Logs</a>
    <?php endif;?>
    
  </aside>
  <main class="main endorsement-main">
    <section class="endorsement-hero">
      <div>
        <span class="endorsement-eyebrow">POLICY CHANGE WORKSPACE</span>
        <h1><?=$pageMode === 'create' ? 'Create Endorsement' : 'Endorsement Management'?></h1>
        <p><?=$pageMode === 'create' ? 'Select a customer, choose the requested change and submit the endorsement.' : 'Review all processed endorsements and filter the list by the Admin or Staff member.'?></p>
      </div>
      <div class="endorsement-hero-actions">
        <?php if($pageMode === 'list'):?>
          <div class="endorsement-hero-stat"><strong><?=number_format(count($endorsementRows))?></strong><span>Endorsements shown</span></div>
          <a class="btn primary" href="<?=e(appUrl('/agency/endorsements.php?mode=create'))?>">+ Create Endorsement</a>
        <?php else:?>
          <a class="btn light" href="<?=e(appUrl('/agency/endorsements.php'))?>">← Back to Endorsements</a>
        <?php endif;?>
      </div>
    </section>
    <?php if($flash):?><div class="alert success"><?=e((string)$flash['message'])?></div><?php endif;?>
    <?php if($error):?><div class="alert error"><?=e($error)?></div><?php endif;?>

    <?php if($pageMode === 'create'):?>
    <section class="panel endorsement-customer-panel">
      <div class="endorsement-section-heading"><div><span class="endorsement-step">STEP 1</span><h2>Select Customer</h2><p>Choose the insured customer requesting a mid-term change.</p></div></div>
      <form method="get" action="<?=e(appUrl('/agency/endorsements.php'))?>" class="endorsement-customer-form">
        <input type="hidden" name="mode" value="create">
        <label>Customer
          <select name="insured_id" required>
            <option value="">Select a customer...</option>
            <?php foreach($customers as $item):?>
              <option value="<?=$item['id']?>" <?=$insuredId===(int)$item['id']?'selected':''?>><?=e($item['legal_name'].' · DOT '.$item['dot_number'])?></option>
            <?php endforeach;?>
          </select>
        </label>
        <button class="btn primary" type="submit">Continue <span aria-hidden="true">→</span></button>
      </form>
      <?php if($customer):?>
        <div class="endorsement-customer-summary">
          <div><span>Selected customer</span><strong><?=e($customer['legal_name'])?></strong><small>DOT <?=e($customer['dot_number'])?></small></div>
          <div><span>Customer email</span><strong><?=e((string)($customer['email'] ?: 'Not saved on insured record'))?></strong><small>Customer portal email will be used as fallback</small></div>
          <div><span>Current records</span><strong><?=count($policies)?> policies</strong><small><?=count($drivers)?> active drivers · <?=count($vehicles)?> active vehicles</small></div>
        </div>
      <?php endif;?>
    </section>

    <?php if($customer && !$policies):?>
      <div class="alert info">This customer has no policy record. Create a policy before processing an endorsement.</div>
    <?php elseif($customer):?>
      <form method="post" class="endorsement-workflow-form" id="endorsement-form">
        <input type="hidden" name="_csrf" value="<?=e(csrfToken())?>">
        <input type="hidden" name="insured_id" value="<?=$insuredId?>">
        <input type="hidden" name="policy_id" value="<?=$selectedPolicyId?>">
        <section class="panel endorsement-status-panel">
          <div class="endorsement-section-heading"><div><h2>Endorsement Status</h2><p>Set the current processing status for this endorsement.</p></div></div>
          <label>Endorsement Status
            <select name="endorsement_status" id="endorsement-status" required>
              <option value="open" <?=((string)($form['endorsement_status']??'open')==='open')?'selected':''?>>Open</option>
              <option value="closed" <?=((string)($form['endorsement_status']??'open')==='closed')?'selected':''?>>Closed</option>
            </select>
          </label>
        </section>

        <section class="panel endorsement-type-panel">
          <div class="endorsement-section-heading"><div><span class="endorsement-step">STEP 2</span><h2>What needs to change?</h2><p>Choose the area where the customer requested an endorsement.</p></div></div>
          <div class="endorsement-type-grid">
            <?php foreach($categoryLabels as $key=>$label):?>
              <label class="endorsement-type-card <?=$selectedCategory===$key?'is-selected':''?>">
                <input type="radio" name="category" value="<?=e($key)?>" <?=$selectedCategory===$key?'checked':''?>>
                <span class="endorsement-type-icon" aria-hidden="true"><?=$key==='driver'?'♙':($key==='vehicle'?'▣':'▤')?></span>
                <strong><?=e($label)?></strong>
                <small><?=$key==='driver'?'Add or remove a driver':($key==='vehicle'?'Add, remove or change vehicle value':'Change premium or policy coverage')?></small>
              </label>
            <?php endforeach;?>
          </div>
          <label class="endorsement-action-label">Select action
            <select name="action_type" id="endorsement-action" required><option value="">Choose an action...</option></select>
          </label>
        </section>

        <section class="panel endorsement-detail-panel" id="endorsement-detail-panel" hidden>
          <div class="endorsement-section-heading"><div><span class="endorsement-step">STEP 3</span><h2>Change details</h2><p>Enter or select the requested changes.</p></div></div>

          <div class="endorsement-fields" data-category="driver" data-action="add" hidden>
            <h3>Add Driver</h3>
            <label>Driver Full Name<input name="driver_full_name" data-required maxlength="180" value="<?=e((string)($form['driver_full_name']??''))?>"></label>
            <label>License Number<input name="driver_license_number" maxlength="100" value="<?=e((string)($form['driver_license_number']??''))?>"></label>
            <label>License State
              <select name="driver_license_state"><option value="">Select state</option>
                <?php foreach(Crud::US_LICENSE_STATES as $code=>$name):?><option value="<?=e($name)?>" <?=((string)($form['driver_license_state']??'')===$name)?'selected':''?>><?=e($name)?></option><?php endforeach;?>
              </select>
            </label>
            <label>Date of Birth<input type="date" name="driver_date_of_birth" value="<?=e((string)($form['driver_date_of_birth']??''))?>"></label>
            <label>Excluded<select name="driver_is_excluded"><option value="0" <?=((string)($form['driver_is_excluded']??'0')==='0')?'selected':''?>>No</option><option value="1" <?=((string)($form['driver_is_excluded']??'')==='1')?'selected':''?>>Yes</option></select></label>

            <input type="hidden" name="driver_coverage_selections_present" value="1">
            <div class="coverage-selection-manager endorsement-coverage-manager">
              <div class="coverage-selection-heading"><div><h3>Insurance Coverages</h3><p>Select all coverages that apply to this driver. You can choose more than one.</p></div><span class="count-pill"><?=count($driverCoverageSelectedKeys)?> selected</span></div>
              <div class="coverage-selection-options">
                <?php foreach(CoverageSelection::LABELS as $coverageKey=>$coverageLabel):?>
                  <label class="coverage-selection-option"><input type="checkbox" name="driver_coverage_selections[]" value="<?=e($coverageKey)?>" <?=in_array($coverageKey,$driverCoverageSelectedKeys,true)?'checked':''?>><span><?=e($coverageLabel)?></span></label>
                <?php endforeach;?>
              </div>
            </div>
          </div>

          <div class="endorsement-fields" data-category="driver" data-action="remove" hidden>
            <h3>Remove Driver</h3>
            <label>Select active driver
              <select name="driver_id" data-required><option value="">Select driver...</option>
                <?php foreach($drivers as $d):?><option value="<?=$d['id']?>" <?=((string)($form['driver_id']??'')===(string)$d['id'])?'selected':''?>><?=e($d['full_name'].($d['license_number']?' · '.$d['license_number']:''))?></option><?php endforeach;?>
              </select>
            </label>
            <p class="endorsement-help">The driver is marked inactive instead of permanently deleted. Historic records remain available.</p>
          </div>

          <div class="endorsement-fields" data-category="vehicle" data-action="add" hidden>
            <h3>Add Vehicle</h3>
            <label data-vehicle-add-field="vehicle_type">Vehicle Type *
              <select name="vehicle_type" data-required>
                <option value="">Select vehicle type...</option>
                <?php foreach(Crud::VEHICLE_TYPES as $vehicleTypeOption):?>
                  <option value="<?=e($vehicleTypeOption)?>" <?=((string)($form['vehicle_type']??'')===$vehicleTypeOption)?'selected':''?>><?=e($vehicleTypeOption)?></option>
                <?php endforeach;?>
              </select>
            </label>
            <label data-vehicle-add-field="vehicle_vin">VIN<input name="vehicle_vin" data-required maxlength="50" value="<?=e((string)($form['vehicle_vin']??''))?>"></label>
            <label data-vehicle-add-field="vehicle_unit_number">Unit Number<input name="vehicle_unit_number" maxlength="40" value="<?=e((string)($form['vehicle_unit_number']??''))?>"></label>
            <label data-vehicle-add-field="vehicle_make">Make<input name="vehicle_make" maxlength="80" value="<?=e((string)($form['vehicle_make']??''))?>"></label>
            <label data-vehicle-add-field="vehicle_model">Model<input name="vehicle_model" maxlength="80" value="<?=e((string)($form['vehicle_model']??''))?>"></label>
            <label data-vehicle-add-field="vehicle_model_year">Model Year<input type="number" name="vehicle_model_year" min="1900" max="2100" value="<?=e((string)($form['vehicle_model_year']??''))?>"></label>
            <label data-vehicle-add-field="vehicle_value_amount"><span class="endorsement-field-label-title">Vehicle Value ($)<span data-vehicle-value-required-marker hidden>*</span></span><input type="text" inputmode="decimal" data-amount-format name="vehicle_value_amount" value="<?=e((string)($form['vehicle_value_amount']??''))?>"></label>

            <input type="hidden" name="vehicle_coverage_selections_present" value="1">
            <div class="coverage-selection-manager endorsement-coverage-manager" data-vehicle-add-coverages>
              <div class="coverage-selection-heading"><div><h3>Insurance Coverages</h3><p>Select all coverages that apply to this vehicle. You can choose more than one.</p></div><span class="count-pill"><?=count($vehicleCoverageSelectedKeys)?> selected</span></div>
              <div class="coverage-selection-options">
                <?php foreach(CoverageSelection::LABELS as $coverageKey=>$coverageLabel):?>
                  <label class="coverage-selection-option"><input type="checkbox" name="vehicle_coverage_selections[]" value="<?=e($coverageKey)?>" <?=in_array($coverageKey,$vehicleCoverageSelectedKeys,true)?'checked':''?>><span><?=e($coverageLabel)?></span></label>
                <?php endforeach;?>
              </div>
            </div>
          </div>

          <div class="endorsement-fields" data-category="vehicle" data-action="remove" hidden>
            <h3>Remove Vehicle</h3>
            <label>Select active vehicle
              <select name="vehicle_id" data-required><option value="">Select vehicle...</option>
                <?php foreach($vehicles as $v):?><option value="<?=$v['id']?>" <?=((string)($form['vehicle_id']??'')===(string)$v['id'])?'selected':''?>><?=e(($v['vehicle_type']?:'Vehicle type not set').' · '.($v['unit_number']?'Unit '.$v['unit_number'].' · ':'').$v['vin'].' · '.trim(($v['model_year']?$v['model_year'].' ':'').($v['make']??'').' '.($v['model']??'')))?></option><?php endforeach;?>
              </select>
            </label>
            <p class="endorsement-help">The vehicle is marked inactive rather than physically deleted.</p>
          </div>

          <div class="endorsement-fields" data-category="vehicle" data-action="value_update" hidden>
            <h3>Update Vehicle Value</h3>
            <label>Select active vehicle
              <select name="vehicle_id" data-required><option value="">Select vehicle...</option>
                <?php foreach($vehicles as $v):?><option value="<?=$v['id']?>" <?=((string)($form['vehicle_id']??'')===(string)$v['id'])?'selected':''?>><?=e(($v['vehicle_type']?:'Vehicle type not set').' · '.($v['unit_number']?'Unit '.$v['unit_number'].' · ':'').$v['vin'].' · Current '.$formatAmount($v['value_amount']))?></option><?php endforeach;?>
              </select>
            </label>
            <label>New Vehicle Value ($)<input type="text" inputmode="decimal" data-amount-format data-required name="vehicle_new_value" value="<?=e((string)($form['vehicle_new_value']??''))?>"></label>
          </div>

          <div class="endorsement-fields" data-category="policy" data-action="amount_update" hidden>
            <h3>Update Policy Amounts</h3>
            <p class="endorsement-help">Enter only the amounts that need to change. Any field left blank will keep its current policy amount.</p>
            <?php foreach(['written_premium'=>'Written Premium','estimated_fee'=>'Estimated Fees','estimated_tax'=>'Estimated Tax','total_premium'=>'Total Premium'] as $amountField=>$amountLabel):?>
              <label><?=e($amountLabel)?> ($)
                <input type="text" inputmode="decimal" data-amount-format name="policy_amounts[<?=e($amountField)?>]" value="<?=e((string)($form['policy_amounts'][$amountField]??''))?>" placeholder="Leave blank to keep current">
                <small class="endorsement-current-value">Current: <?=e((string)($selectedPolicy[$amountField]??'Not set'))?></small>
              </label>
            <?php endforeach;?>
          </div>

          <div class="endorsement-fields" data-category="policy" data-action="coverage_add" hidden>
            <h3>Add Coverage</h3>
            <label>Coverage to Add
              <select name="coverage_type" id="endorsement-coverage-add-type" data-required>
                <option value="">Select coverage...</option>
                <?php foreach($addableCoverageTypes as $key=>$label):$alreadyIncluded=in_array($key,$selectedCoverageKeys,true);?>
                  <option value="<?=e($key)?>" <?=$alreadyIncluded?'disabled':''?> <?=((string)($form['coverage_type']??'')===$key)?'selected':''?>><?=e($label)?><?=$alreadyIncluded?' — Already included':''?></option>
                <?php endforeach;?>
              </select>
            </label>
            <p class="endorsement-help">All four supported coverages are listed here. A coverage already included in this policy is shown as “Already included” and cannot be added a second time.</p>

            <div class="endorsement-coverage-subform" data-coverage-add-form="commercial_general_liability" hidden>
              <h4>Commercial General Liability Details</h4>
              <label>Policy Number
                <input name="coverage_add_cgl_policy_number" maxlength="100" value="<?=e((string)($form['coverage_add_cgl_policy_number']??($selectedPolicyCoverageData['commercial_general_liability']['policy_number']??'')))?>">
              </label>
              <label>Policy Start Date
                <input type="date" name="coverage_add_cgl_effective_date" value="<?=e((string)($form['coverage_add_cgl_effective_date']??($selectedPolicyCoverageData['commercial_general_liability']['effective_date']??'')))?>">
              </label>
              <label>Policy End Date
                <input type="date" name="coverage_add_cgl_expiration_date" value="<?=e((string)($form['coverage_add_cgl_expiration_date']??($selectedPolicyCoverageData['commercial_general_liability']['expiration_date']??'')))?>">
              </label>
              <?php $cglAddLimits=is_array($selectedPolicyCoverageData['commercial_general_liability']['limits']??null)?$selectedPolicyCoverageData['commercial_general_liability']['limits']:[];?>
              <?php foreach(['each_occurrence'=>'Each Occurrence','damage_to_rented_premises'=>'Damage to Rented Premises','medical_expense'=>'Medical Expense (Any One Person)','personal_advertising_injury'=>'Personal & Advertising Injury','general_aggregate'=>'General Aggregate','products_completed_operations_aggregate'=>'Products - Completed Operations Aggregate'] as $limitField=>$limitLabel):?>
                <label><?=e($limitLabel)?> ($)
                  <input type="text" inputmode="decimal" data-amount-format name="coverage_add_cgl_limits[<?=e($limitField)?>]" value="<?=e((string)($form['coverage_add_cgl_limits'][$limitField]??($cglAddLimits[$limitField]??'')))?>" placeholder="0.00">
                </label>
              <?php endforeach;?>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-add-form="automobile_liability" hidden>
              <h4>Automobile Liability Details</h4>
              <label>Policy Number
                <input type="text" name="coverage_add_auto_policy_number" maxlength="100" value="<?=e((string)($form['coverage_add_auto_policy_number']??($selectedPolicyCoverageData['automobile_liability']['policy_number']??$selectedPolicy['policy_number']??'')))?>">
              </label>
              <label>Policy Start Date
                <input type="date" name="coverage_add_auto_effective_date" value="<?=e((string)($form['coverage_add_auto_effective_date']??($selectedPolicyCoverageData['automobile_liability']['effective_date']??$selectedPolicy['effective_date']??'')))?>">
              </label>
              <label>Policy End Date
                <input type="date" name="coverage_add_auto_expiration_date" value="<?=e((string)($form['coverage_add_auto_expiration_date']??($selectedPolicyCoverageData['automobile_liability']['expiration_date']??$selectedPolicy['expiration_date']??'')))?>">
              </label>
              <label>Combined Single Limit (Each Accident) ($)
                <input type="text" inputmode="decimal" data-amount-format name="coverage_add_auto_combined_single_limit" value="<?=e((string)($form['coverage_add_auto_combined_single_limit']??($selectedPolicyCoverageData['combined_single_limit']??'')))?>" placeholder="0.00">
              </label>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-add-form="physical_damage" hidden>
              <h4>Physical Damage Details</h4>
              <label>Policy Number
                <input name="coverage_add_physical_damage_policy_number" maxlength="100" value="<?=e((string)($form['coverage_add_physical_damage_policy_number']??($selectedPolicyCoverageData['physical_damage']['policy_number']??'')))?>">
              </label>
              <label>Policy Start Date
                <input type="date" name="coverage_add_physical_damage_effective_date" value="<?=e((string)($form['coverage_add_physical_damage_effective_date']??($selectedPolicyCoverageData['physical_damage']['effective_date']??'')))?>">
              </label>
              <label>Policy End Date
                <input type="date" name="coverage_add_physical_damage_expiration_date" value="<?=e((string)($form['coverage_add_physical_damage_expiration_date']??($selectedPolicyCoverageData['physical_damage']['expiration_date']??'')))?>">
              </label>
              <label>Amount / Limit ($)
                <input type="text" inputmode="decimal" data-amount-format name="coverage_add_physical_damage_amount" value="<?=e((string)($form['coverage_add_physical_damage_amount']??($selectedPolicyCoverageData['physical_damage']['amount']??'')))?>" placeholder="0.00">
              </label>
              <label>Description
                <input name="coverage_add_physical_damage_description" maxlength="250" value="<?=e((string)($form['coverage_add_physical_damage_description']??($selectedPolicyCoverageData['physical_damage']['description']??'')))?>">
              </label>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-add-form="motor_truck_cargo" hidden>
              <h4>Motor Truck Cargo Details</h4>
              <label>Policy Number
                <input name="coverage_add_motor_truck_cargo_policy_number" maxlength="100" value="<?=e((string)($form['coverage_add_motor_truck_cargo_policy_number']??($selectedPolicyCoverageData['motor_truck_cargo']['policy_number']??'')))?>">
              </label>
              <label>Policy Start Date
                <input type="date" name="coverage_add_motor_truck_cargo_effective_date" value="<?=e((string)($form['coverage_add_motor_truck_cargo_effective_date']??($selectedPolicyCoverageData['motor_truck_cargo']['effective_date']??'')))?>">
              </label>
              <label>Policy End Date
                <input type="date" name="coverage_add_motor_truck_cargo_expiration_date" value="<?=e((string)($form['coverage_add_motor_truck_cargo_expiration_date']??($selectedPolicyCoverageData['motor_truck_cargo']['expiration_date']??'')))?>">
              </label>
              <label>Amount / Limit ($)
                <input type="text" inputmode="decimal" data-amount-format name="coverage_add_motor_truck_cargo_amount" value="<?=e((string)($form['coverage_add_motor_truck_cargo_amount']??($selectedPolicyCoverageData['motor_truck_cargo']['amount']??'')))?>" placeholder="0.00">
              </label>
              <label>Description
                <input name="coverage_add_motor_truck_cargo_description" maxlength="250" value="<?=e((string)($form['coverage_add_motor_truck_cargo_description']??($selectedPolicyCoverageData['motor_truck_cargo']['description']??'')))?>">
              </label>
            </div>
            <p class="endorsement-help">The selected coverage and the details entered above are saved together in this endorsement. Empty optional fields are not used to erase existing policy data.</p>
          </div>

          <div class="endorsement-fields" data-category="policy" data-action="coverage_remove" hidden>
            <h3>Remove Coverage</h3>
            <label>Coverage to Remove
              <select name="coverage_type" data-required><option value="">Select coverage...</option><?php foreach($coverageTypes as $key=>$label):if(!in_array($key,$selectedCoverageKeys,true))continue;?><option value="<?=e($key)?>"><?=e($label)?></option><?php endforeach;?></select>
            </label>
            <p class="endorsement-help">Only the chosen coverage is removed from the policy. Before and after data is retained in the endorsement history.</p>
          </div>

          <div class="endorsement-fields" data-category="policy" data-action="coverage_amount_update" hidden>
            <h3>Update Coverage Amounts</h3>
            <label>Coverage
              <select name="coverage_type" id="endorsement-coverage-type" data-required>
                <option value="">Select coverage...</option>
                <?php foreach($coverageTypes as $key=>$label):if(!in_array($key,$selectedCoverageKeys,true)||!in_array($key,['commercial_general_liability','automobile_liability','physical_damage','motor_truck_cargo','umbrella_liability','excess_liability'],true))continue;?>
                  <option value="<?=e($key)?>" <?=((string)($form['coverage_type']??'')===$key)?'selected':''?>><?=e($label)?></option>
                <?php endforeach;?>
              </select>
            </label>

            <div class="endorsement-coverage-subform" data-coverage-amount-form="commercial_general_liability" hidden>
              <h4>Commercial General Liability Limits</h4>
              <?php $cglCurrentLimits=is_array($selectedPolicyCoverageData['commercial_general_liability']['limits']??null)?$selectedPolicyCoverageData['commercial_general_liability']['limits']:[];?>
              <?php foreach(['each_occurrence'=>'Each Occurrence','damage_to_rented_premises'=>'Damage to Rented Premises','medical_expense'=>'Medical Expense (Any One Person)','personal_advertising_injury'=>'Personal & Advertising Injury','general_aggregate'=>'General Aggregate','products_completed_operations_aggregate'=>'Products - Completed Operations Aggregate'] as $limitField=>$limitLabel):?>
                <label><?=e($limitLabel)?> ($)
                  <input type="text" inputmode="decimal" data-amount-format name="coverage_amounts[<?=e($limitField)?>]" value="<?=e((string)($form['coverage_amounts'][$limitField]??''))?>" placeholder="Leave blank to keep current">
                  <small class="endorsement-current-value">Current: <?=e((string)($cglCurrentLimits[$limitField]??'Not set'))?></small>
                </label>
              <?php endforeach;?>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-amount-form="automobile_liability" hidden>
              <h4>Automobile Liability Limit</h4>
              <label>Combined Single Limit (Each Accident) ($)
                <input type="text" inputmode="decimal" data-amount-format name="coverage_amounts[combined_single_limit]" value="<?=e((string)($form['coverage_amounts']['combined_single_limit']??''))?>" placeholder="Leave blank to keep current">
                <small class="endorsement-current-value">Current: <?=e((string)($selectedPolicyCoverageData['combined_single_limit']??'Not set'))?></small>
              </label>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-amount-form="physical_damage" hidden>
              <h4>Physical Damage Description</h4>
              <label>Description (enter amount/details here)
                <input type="text" name="coverage_amounts[description]" maxlength="250" value="<?=e((string)($form['coverage_amounts']['description']??''))?>" placeholder="Enter amount or coverage details">
                <small class="endorsement-current-value">Current Description: <?=e((string)($selectedPolicyCoverageData['physical_damage']['description']??'Not set'))?></small>
              </label>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-amount-form="motor_truck_cargo" hidden>
              <h4>Motor Truck Cargo Description</h4>
              <label>Description (enter amount/details here)
                <input type="text" name="coverage_amounts[description]" maxlength="250" value="<?=e((string)($form['coverage_amounts']['description']??''))?>" placeholder="Enter amount or coverage details">
                <small class="endorsement-current-value">Current Description: <?=e((string)($selectedPolicyCoverageData['motor_truck_cargo']['description']??'Not set'))?></small>
              </label>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-amount-form="umbrella_liability" hidden>
              <h4>Umbrella Liability Deductible / Retention</h4>
              <label>Deductible / Retention Amount ($)
                <input type="text" inputmode="decimal" data-amount-format name="coverage_amounts[deductible_retention_amount]" value="<?=e((string)($form['coverage_amounts']['deductible_retention_amount']??''))?>" placeholder="Leave blank to keep current">
                <small class="endorsement-current-value">Current: <?=e((string)($selectedPolicyCoverageData['deductible_retention_amount']??'Not set'))?></small>
              </label>
            </div>

            <div class="endorsement-coverage-subform" data-coverage-amount-form="excess_liability" hidden>
              <h4>Excess Liability Deductible / Retention</h4>
              <label>Deductible / Retention Amount ($)
                <input type="text" inputmode="decimal" data-amount-format name="coverage_amounts[deductible_retention_amount]" value="<?=e((string)($form['coverage_amounts']['deductible_retention_amount']??''))?>" placeholder="Leave blank to keep current">
                <small class="endorsement-current-value">Current: <?=e((string)($selectedPolicyCoverageData['deductible_retention_amount']??'Not set'))?></small>
              </label>
            </div>
            <p class="endorsement-help">Enter the new amount or description for the selected coverage. For Physical Damage and Motor Truck Cargo, enter the amount/details in the Description field. Leave blank to keep the current value.</p>
          </div>
        </section>

        <section class="panel endorsement-review-panel" id="endorsement-review-panel" hidden>
          <div class="endorsement-section-heading"><div><span class="endorsement-step">STEP 4</span><h2>Review & Submit</h2><p>Check the customer and requested change.</p></div></div>
          <div class="endorsement-review-grid">
            <div><span>Customer</span><strong><?=e($customer['legal_name'])?></strong></div>
            <div><span>Change Area</span><strong id="endorsement-review-category">Driver</strong></div>
            <div><span>Action</span><strong id="endorsement-review-action">Choose an action</strong></div>
            <div><span>Endorsement Status</span><strong id="endorsement-review-status">Open</strong></div>
          </div>
          <div class="endorsement-email-note">An email notification will be attempted to the customer's registered email. Email status is retained with the endorsement history.</div>
          <div class="endorsement-form-actions"><button class="btn primary" type="submit">Submit Endorsement</button><a class="btn light" href="<?=e(appUrl('/agency/endorsements.php?insured_id='.$insuredId.'&mode=create'))?>">Cancel</a></div>
        </section>
      </form>
    <?php endif;?>

    <?php else:?>
    <section class="panel endorsement-history-panel">
      <div class="endorsement-section-heading endorsement-history-heading">
        <div><span class="endorsement-step">HISTORY</span><h2>Endorsement List</h2><p>Search endorsement records or filter by the Admin or Staff member who processed them.</p></div>
        <span class="endorsement-history-count"><?=number_format(count($endorsementRows))?> records</span>
      </div>
      <div class="endorsement-list-toolbar">
        <form method="get" action="<?=e(appUrl('/agency/endorsements.php'))?>" class="endorsement-filter-form">
          <input type="hidden" name="mode" value="list">
          <label class="endorsement-search-field">Search
            <input type="search" name="q" value="<?=e($endorsementSearch)?>" placeholder="Endorsement #, customer, DOT, policy, change...">
          </label>
          <label>Processed By
            <select name="staff_id">
              <option value="0" <?=$staffFilter===0?'selected':''?>>All</option>
              <?php foreach($staffOptions as $staffOption):?>
                <option value="<?=(int)$staffOption['id']?>" <?=$staffFilter===(int)$staffOption['id']?'selected':''?>><?=e($staffOption['full_name'].' · '.ucfirst((string)$staffOption['role']))?></option>
              <?php endforeach;?>
            </select>
          </label>
          <button class="btn light" type="submit">Apply Filter</button>
          <?php if($staffFilter>0||$endorsementSearch!==''):?><a class="btn light" href="<?=e(appUrl('/agency/endorsements.php'))?>">Clear</a><?php endif;?>
        </form>
      </div>
      <div class="table-wrap">
        <table class="endorsement-table has-sticky-actions">
          <thead><tr><th>Endorsement</th><th>Customer</th><th>Policy</th><th>Change</th><th>Status</th><th>Processed By</th><th>Email</th><th>Date (UTC)</th><th class="sticky-action-column">Actions</th></tr></thead>
          <tbody>
          <?php foreach($endorsementRows as $row):?>
            <?php $decoded=json_decode((string)$row['changes_json'],true);$decoded=is_array($decoded)?$decoded:[];?>
            <tr>
              <td><strong><?=e($row['endorsement_number'])?></strong></td>
              <td><?=e($row['legal_name'])?><small class="endorsement-table-sub">DOT <?=e($row['dot_number'])?></small></td>
              <td><?=!empty($row['linked_policy_id'])?'Policy Record #'.(int)$row['linked_policy_id']:'—'?></td>
              <td><span class="endorsement-category-pill"><?=e(ucfirst((string)$row['category']))?></span><small class="endorsement-table-sub"><?=e($row['summary'])?></small></td>
              <td>
                <?php $rowStatus = strtolower((string)($row['status'] ?? 'open')); if (!in_array($rowStatus, ['open','closed'], true)) $rowStatus = 'open'; ?>
                <div class="endorsement-status-cell">
                  <span class="endorsement-record-status is-<?=e($rowStatus)?>"><?=e(ucfirst($rowStatus))?></span>
                  <form method="post" action="<?=e(appUrl('/agency/endorsements.php'))?>" class="endorsement-status-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrfToken())?>">
                    <input type="hidden" name="endorsement_action" value="set_status">
                    <input type="hidden" name="id" value="<?=(int)$row['id']?>">
                    <input type="hidden" name="return_staff_id" value="<?=$staffFilter?>">
                    <select name="endorsement_status" aria-label="Change status for <?=e((string)$row['endorsement_number'])?>">
                      <option value="open" <?=$rowStatus === 'open' ? 'selected' : ''?>>Open</option>
                      <option value="closed" <?=$rowStatus === 'closed' ? 'selected' : ''?>>Closed</option>
                    </select>
                    <button class="btn light small-btn" type="submit">Save</button>
                  </form>
                </div>
              </td>
              <td><?=e((string)($row['actor_name']??'Deleted user'))?><small class="endorsement-table-sub"><?=e(ucfirst((string)$row['actor_role']))?></small></td>
              <td><span class="endorsement-email-status is-<?=e((string)$row['email_status'])?>"><?=e(str_replace('_',' ',(string)$row['email_status']))?></span><?php if(!empty($row['email_to'])):?><small class="endorsement-table-sub"><?=e($row['email_to'])?></small><?php endif;?></td>
              <td><?=e((string)$row['created_at'])?></td>
              <td class="sticky-action-column"><div class="endorsement-row-actions">
                <a class="btn light small-btn endorsement-view-button" href="<?=e(appUrl('/agency/endorsement-view.php?id='.(int)$row['id']))?>">View</a>
                <form method="post" action="<?=e(appUrl('/agency/endorsements.php'))?>" class="endorsement-delete-form" onsubmit="return confirm('Delete this endorsement history record? This action cannot be undone and will not reverse the original policy, driver or vehicle change.');">
                  <input type="hidden" name="_csrf" value="<?=e(csrfToken())?>">
                  <input type="hidden" name="endorsement_action" value="delete">
                  <input type="hidden" name="id" value="<?=(int)$row['id']?>">
                  <input type="hidden" name="return_staff_id" value="<?=$staffFilter?>">
                  <input type="hidden" name="confirm_delete" value="1">
                  <button class="btn light small-btn endorsement-delete-button" type="submit">Delete</button>
                </form>
              </div></td>
            </tr>
          <?php endforeach;?>
          <?php if(!$endorsementRows):?><tr><td colspan="9" class="muted endorsement-empty"><?=($endorsementSearch!==''||$staffFilter>0)?'No endorsements match your search or filter.':'No endorsements have been processed yet.'?></td></tr><?php endif;?>
          </tbody>
        </table>
      </div>
    </section>
    <?php endif;?>
  </main>
</div>
<script>
(function () {
  const form = document.getElementById('endorsement-form');
  if (!form) return;
  const categories = Array.from(form.querySelectorAll('input[name="category"]'));
  const action = document.getElementById('endorsement-action');
  const detailPanel = document.getElementById('endorsement-detail-panel');
  const reviewPanel = document.getElementById('endorsement-review-panel');
  const sections = Array.from(form.querySelectorAll('.endorsement-fields'));
  const labels = {driver:'Driver',vehicle:'Vehicle',policy:'Policy'};
  const options = {
    driver:[['add','Add Driver'],['remove','Remove Driver']],
    vehicle:[['add','Add Vehicle'],['remove','Remove Vehicle'],['value_update','Update Vehicle Value']],
    policy:[['amount_update','Update Policy Amount'],['coverage_add','Add Coverage'],['coverage_remove','Remove Coverage'],['coverage_amount_update','Update Coverage Amount']]
  };
  const actionLabels = {};
  Object.keys(options).forEach(function (key) { options[key].forEach(function (item) { actionLabels[item[0]]=item[1]; }); });

  function category() {
    const selected = categories.find(function (item) { return item.checked; });
    return selected ? selected.value : '';
  }

  function updateCoverageAmountFields() {
    const coverage = document.getElementById('endorsement-coverage-type');
    const parent = form.querySelector('.endorsement-fields[data-category="policy"][data-action="coverage_amount_update"]');
    if (!coverage || !parent) return;
    parent.querySelectorAll('[data-coverage-amount-form]').forEach(function (section) {
      const active = !parent.hidden && section.dataset.coverageAmountForm === coverage.value;
      section.hidden = !active;
      section.querySelectorAll('input,select,textarea').forEach(function (control) { control.disabled = !active; });
    });
  }

  function updateCoverageAddFields() {
    const coverage = document.getElementById('endorsement-coverage-add-type');
    const parent = form.querySelector('.endorsement-fields[data-category="policy"][data-action="coverage_add"]');
    if (!coverage || !parent) return;
    parent.querySelectorAll('[data-coverage-add-form]').forEach(function (section) {
      const active = !parent.hidden && section.dataset.coverageAddForm === coverage.value;
      section.hidden = !active;
      section.querySelectorAll('input,select,textarea').forEach(function (control) { control.disabled = !active; });
    });
  }

  function updateVehicleAddFields() {
    const section = form.querySelector('.endorsement-fields[data-category="vehicle"][data-action="add"]');
    if (!section) return;
    const typeControl = section.querySelector('[name="vehicle_type"]');
    if (!typeControl) return;
    const normalize = function (value) { return String(value || '').toLowerCase().replace(/[^a-z]/g, ''); };
    const valueOnly = ['nonownedtrailer', 'trailerinterchange'].includes(normalize(typeControl.value));
    const sectionActive = !section.hidden;
    section.querySelectorAll('[data-vehicle-add-field]').forEach(function (label) {
      const field = label.dataset.vehicleAddField || '';
      const visible = !valueOnly || field === 'vehicle_type' || field === 'vehicle_value_amount';
      label.hidden = !visible;
      label.style.display = visible ? '' : 'none';
      label.querySelectorAll('input,select,textarea').forEach(function (control) {
        control.disabled = !sectionActive || !visible;
        control.required = sectionActive && visible && (valueOnly
          ? field === 'vehicle_value_amount' || control.hasAttribute('data-required')
          : control.hasAttribute('data-required'));
      });
    });
    const valueRequiredMarker = section.querySelector('[data-vehicle-value-required-marker]');
    if (valueRequiredMarker) {
      valueRequiredMarker.hidden = !valueOnly;
      valueRequiredMarker.style.display = valueOnly ? '' : 'none';
    }
    const coverageManager = section.querySelector('[data-vehicle-add-coverages]');
    if (coverageManager) {
      coverageManager.hidden = valueOnly;
      coverageManager.style.display = valueOnly ? 'none' : '';
      coverageManager.querySelectorAll('input,select,textarea,button').forEach(function (control) {
        control.disabled = !sectionActive || valueOnly;
      });
    }
  }

  function render() {
    const cat = category();
    const previousAction = action.value;
    action.replaceChildren();
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = 'Choose an action...';
    action.appendChild(placeholder);
    (options[cat] || []).forEach(function (item) {
      const option = document.createElement('option');
      option.value = item[0];
      option.textContent = item[1];
      action.appendChild(option);
    });
    if ((options[cat] || []).some(function (item) { return item[0] === previousAction; })) action.value = previousAction;

    const activeSection = sections.find(function (section) {
      return section.dataset.category === cat && section.dataset.action === action.value;
    }) || null;
    sections.forEach(function (section) {
      const active = section === activeSection;
      section.hidden = !active;
      section.querySelectorAll('input,select,textarea').forEach(function (control) {
        control.disabled = !active;
        control.required = active && control.hasAttribute('data-required');
      });
    });
    detailPanel.hidden = !activeSection;
    reviewPanel.hidden = !activeSection;
    document.getElementById('endorsement-review-category').textContent = labels[cat] || '—';
    document.getElementById('endorsement-review-action').textContent = actionLabels[action.value] || 'Choose an action';
    const statusSelect = form.querySelector('select[name="endorsement_status"]');
    const statusReview = document.getElementById('endorsement-review-status');
    if (statusReview) statusReview.textContent = statusSelect && statusSelect.selectedOptions[0] ? statusSelect.selectedOptions[0].textContent : 'Open';
    updateCoverageAmountFields();
    updateCoverageAddFields();
    updateVehicleAddFields();
  }

  categories.forEach(function (item) {
    item.addEventListener('change', function () {
      document.querySelectorAll('.endorsement-type-card').forEach(function (card) {
        card.classList.toggle('is-selected', card.querySelector('input').checked);
      });
      render();
    });
  });
  action.addEventListener('change', render);
  const vehicleTypeControl = form.querySelector('.endorsement-fields[data-category="vehicle"][data-action="add"] [name="vehicle_type"]');
  if (vehicleTypeControl) vehicleTypeControl.addEventListener('change', updateVehicleAddFields);
  const endorsementStatusControl = form.querySelector('select[name="endorsement_status"]');
  if (endorsementStatusControl) {
    endorsementStatusControl.addEventListener('change', function () {
      const reviewStatus = document.getElementById('endorsement-review-status');
      if (reviewStatus) {
        reviewStatus.textContent = endorsementStatusControl.selectedOptions[0]
          ? endorsementStatusControl.selectedOptions[0].textContent
          : 'Open';
      }
    });
  }
  const coverage = document.getElementById('endorsement-coverage-type');
  if (coverage) coverage.addEventListener('change', updateCoverageAmountFields);
  const addCoverage = document.getElementById('endorsement-coverage-add-type');
  if (addCoverage) addCoverage.addEventListener('change', updateCoverageAddFields);
  const oldAction = <?=json_encode($selectedAction,JSON_UNESCAPED_SLASHES)?>;
  if (oldAction) action.value = oldAction;
  render();
})();
</script>
</body>
</html>
