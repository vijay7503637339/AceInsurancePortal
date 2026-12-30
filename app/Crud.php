<?php
declare(strict_types=1);
namespace AcePortal;
final class Crud {
 public const VEHICLE_TYPES = ['Truck','Trailer','Non-Owned Trailer','Trailer Interchange'];
 public const VALUE_ONLY_VEHICLE_TYPES = ['Non-Owned Trailer','Trailer Interchange'];
 public static function isValueOnlyVehicleType(string $type):bool {
  $normalized=preg_replace('/[^a-z]/i','',strtolower(trim($type)))??'';
  return in_array($normalized,['nonownedtrailer','trailerinterchange'],true);
 }
 public const US_LICENSE_STATES = [
  'AL' => 'Alabama',
  'AK' => 'Alaska',
  'AZ' => 'Arizona',
  'AR' => 'Arkansas',
  'CA' => 'California',
  'CO' => 'Colorado',
  'CT' => 'Connecticut',
  'DE' => 'Delaware',
  'DC' => 'District of Columbia',
  'FL' => 'Florida',
  'GA' => 'Georgia',
  'HI' => 'Hawaii',
  'ID' => 'Idaho',
  'IL' => 'Illinois',
  'IN' => 'Indiana',
  'IA' => 'Iowa',
  'KS' => 'Kansas',
  'KY' => 'Kentucky',
  'LA' => 'Louisiana',
  'ME' => 'Maine',
  'MD' => 'Maryland',
  'MA' => 'Massachusetts',
  'MI' => 'Michigan',
  'MN' => 'Minnesota',
  'MS' => 'Mississippi',
  'MO' => 'Missouri',
  'MT' => 'Montana',
  'NE' => 'Nebraska',
  'NV' => 'Nevada',
  'NH' => 'New Hampshire',
  'NJ' => 'New Jersey',
  'NM' => 'New Mexico',
  'NY' => 'New York',
  'NC' => 'North Carolina',
  'ND' => 'North Dakota',
  'OH' => 'Ohio',
  'OK' => 'Oklahoma',
  'OR' => 'Oregon',
  'PA' => 'Pennsylvania',
  'RI' => 'Rhode Island',
  'SC' => 'South Carolina',
  'SD' => 'South Dakota',
  'TN' => 'Tennessee',
  'TX' => 'Texas',
  'UT' => 'Utah',
  'VT' => 'Vermont',
  'VA' => 'Virginia',
  'WA' => 'Washington',
  'WV' => 'West Virginia',
  'WI' => 'Wisconsin',
  'WY' => 'Wyoming',
 ];
 public const ENTITIES=[
 'insureds'=>['label'=>'Insured Customers','table'=>'insureds','fields'=>['legal_name'=>['Legal Name','text',true],'status'=>['DOT Status','select:active,inactive',true],'dba_name'=>['DBA Name','text',false],'dot_number'=>['DOT Number','text',true],'email'=>['Email','email',false],'phone'=>['Phone','text',false],'address_line1'=>['Address','text',false],'city'=>['City','text',false],'state'=>['State','text',false],'postal_code'=>['ZIP','text',false]]],
 'vehicles'=>['label'=>'Vehicles','table'=>'vehicles','fields'=>['vehicle_type'=>['Vehicle Type','select:Truck,Trailer,Non-Owned Trailer,Trailer Interchange',true],'insured_id'=>['Insured Customer','insured_select',true],'vin'=>['VIN','text',true],'unit_number'=>['Unit Number','text',false],'make'=>['Make','text',true],'model'=>['Model','text',false],'model_year'=>['Model Year','number',true],'value_amount'=>['Value','decimal',false],'status'=>['Status','select:active,inactive',true]]],
 'policies'=>['label'=>'Policies','table'=>'policies','fields'=>['insured_id'=>['Insured Customer','insured_select',true],'insurer_a_name'=>['Insurer A — Company Name','text',false],'insurer_a_naic'=>['Insurer A — NAIC Number','text',false],'insurer_b_name'=>['Insurer B — Company Name','text',false],'insurer_b_naic'=>['Insurer B — NAIC Number','text',false],'insurer_c_name'=>['Insurer C — Company Name','text',false],'insurer_c_naic'=>['Insurer C — NAIC Number','text',false],'insurer_d_name'=>['Insurer D — Company Name','text',false],'insurer_d_naic'=>['Insurer D — NAIC Number','text',false],'insurer_e_name'=>['Insurer E — Company Name','text',false],'insurer_e_naic'=>['Insurer E — NAIC Number','text',false],'insurer_f_name'=>['Insurer F — Company Name','text',false],'insurer_f_naic'=>['Insurer F — NAIC Number','text',false],'business_line'=>['Business Line','text',false],'broker_name'=>['Broker','text',false],'finance_company'=>['Finance Company','text',false],'written_premium'=>['Written Premium','decimal',false],'estimated_fee'=>['Estimated Fee','decimal',false],'estimated_tax'=>['Estimated Tax','decimal',false],'total_premium'=>['Total Premium','decimal',false],'status'=>['Status','select:draft,active,expired,cancelled',true]]],
 'drivers'=>['label'=>'Drivers','table'=>'drivers','fields'=>['insured_id'=>['Insured Customer','insured_select',true],'full_name'=>['Driver Name','text',true],'license_number'=>['License Number','text',false],'license_state'=>['License State','license_state',false],'date_of_birth'=>['Date of Birth','date',false],'is_excluded'=>['Excluded','select:0,1',true],'status'=>['Status','select:active,inactive',true]]]
 ];
 public static function entity(string $key):array { if(!isset(self::ENTITIES[$key])) throw new \InvalidArgumentException('Unknown entity'); return self::ENTITIES[$key]; }
 public static function rows(string $key):array { $e=self::entity($key); return \db()->query('SELECT * FROM `'.$e['table'].'` ORDER BY id DESC LIMIT 500')->fetchAll(); }
 public static function find(string $key,int $id):?array { $e=self::entity($key); $q=\db()->prepare('SELECT * FROM `'.$e['table'].'` WHERE id=:id'); $q->execute(['id'=>$id]); return $q->fetch()?:null; }
 public static function save(string $key,array $input,?int $id,int $actorId):int {
  $e=self::entity($key); $data=[];
  $isValueOnlyVehicle=$key==='vehicles'&&self::isValueOnlyVehicleType((string)($input['vehicle_type']??''));
  foreach($e['fields'] as $field=>$meta) {
   $v=$input[$field]??null; $v=is_string($v)?trim($v):$v; if($v==='')$v=null;
   if($isValueOnlyVehicle&&in_array($field,['vin','unit_number','make','model','model_year'],true))$v=null;
   if($isValueOnlyVehicle&&$field==='status')$v='active';
   if($key==='drivers'&&$field==='license_state'&&$v!==null) {
    $licenseState=trim((string)$v);
    $licenseStateCode=strtoupper($licenseState);
    if(isset(self::US_LICENSE_STATES[$licenseStateCode])) {
     $v=self::US_LICENSE_STATES[$licenseStateCode];
    } elseif(!in_array($licenseState,self::US_LICENSE_STATES,true)) {
     $existingLicenseState=$id!==null?self::find($key,$id):null;
     $previousLicenseState=trim((string)($existingLicenseState['license_state']??''));
     if($previousLicenseState===''||$previousLicenseState!==$licenseState) {
      throw new \InvalidArgumentException('Select a valid U.S. license state from the list.');
     }
    }
   }
   if($meta[1]==='decimal'&&$v!==null) { $rawAmount=(string)$v; if(!preg_match('/^\$?-?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/',$rawAmount)) throw new \InvalidArgumentException($meta[0].' must be a valid amount.'); $v=str_replace([',', '$'], '', $rawAmount); }
   $isRequired=$meta[2]&&!($isValueOnlyVehicle&&in_array($field,['vin','make','model_year','status'],true));
   if($isValueOnlyVehicle&&$field==='value_amount')$isRequired=true;
   if($isRequired&&$v===null)throw new \InvalidArgumentException($meta[0].' is required.');
   if($meta[1]==='email'&&$v!==null&&!filter_var($v,FILTER_VALIDATE_EMAIL))throw new \InvalidArgumentException('Enter a valid email.');
   if(in_array($meta[1],['number','decimal'],true)&&$v!==null&&!is_numeric($v))throw new \InvalidArgumentException($meta[0].' must be numeric.');
   if(str_starts_with($meta[1],'select:')&&$v!==null&&!in_array((string)$v,explode(',',substr($meta[1],7)),true))throw new \InvalidArgumentException('Invalid '.$meta[0]);
   if($field==='dot_number'&&$v!==null)$v=preg_replace('/\\s+/','',(string)$v);
   $data[$field]=$v;
  }
  // Persist the selected coverage types independently on each vehicle and driver.
  if($isValueOnlyVehicle) {
   $data['coverage_selections']=json_encode([],JSON_THROW_ON_ERROR);
  } elseif(in_array($key,['vehicles','drivers'],true)&&array_key_exists('coverage_selections_present',$input)) {
   $validatedSelections=CoverageSelection::validate($input['coverage_selections']??[]);
   $data['coverage_selections']=json_encode($validatedSelections,JSON_THROW_ON_ERROR);
  }

  // Keep carrier_name synchronized for legacy pages/data integrations; Insurer A is the primary carrier.
  if($key==='policies') {
   $data['carrier_name']=$data['insurer_a_name']??null;
   $coverage=[];
   $existingPolicy=$id!==null?self::find($key,$id):null;
   if($existingPolicy&&is_string($existingPolicy['coverage_data']??null)&&$existingPolicy['coverage_data']!=='') {
    $decoded=json_decode((string)$existingPolicy['coverage_data'],true);
    if(is_array($decoded)) $coverage=$decoded;
   }
   if(array_key_exists('insurance_types_present',$input)) {
    $allowedTypes=['commercial_general_liability','automobile_liability','physical_damage','motor_truck_cargo','umbrella_liability','excess_liability','workers_compensation_employers_liability'];
    $rawTypes=is_array($input['insurance_types']??null)?array_map('strval',$input['insurance_types']):[];
    $types=array_values(array_unique(array_intersect($allowedTypes,$rawTypes)));
    $coverage['insurance_types']=$types;

    $rawCarriers=is_array($input['insurance_carriers']??null)?$input['insurance_carriers']:[];
    $carriers=[];
    foreach($types as $type) {
     $letter=strtoupper(trim((string)($rawCarriers[$type]??'A')));
     $carriers[$type]=in_array($letter,['A','B','C','D','E','F'],true)?$letter:'A';
    }
    $coverage['insurance_carriers']=$carriers;
   }
   if(array_key_exists('coverage_options_present',$input)) {
    $allowedOptions=[
     'commercial_general_liability'=>['claims_made','occur','aggregate_policy','aggregate_project','aggregate_location'],
     'automobile_liability'=>['any_auto','all_owned_autos','hired_autos','scheduled_autos','non_owned_autos'],
     'umbrella_liability'=>['occur','claims_made','deductible','retention'],
     'excess_liability'=>['occur','claims_made','deductible','retention'],
     'workers_compensation_employers_liability'=>['per_statute','other','excluded_yes','excluded_no','excluded_na']
    ];
    $rawOptions=is_array($input['coverage_options']??null)?$input['coverage_options']:[];
    $cleanOptions=[];
    foreach($allowedOptions as $group=>$allowed) {
     $rawGroup=is_array($rawOptions[$group]??null)?array_map('strval',$rawOptions[$group]):[];
     if(!in_array($group,$coverage['insurance_types']??[],true)) $rawGroup=[];
     $cleanOptions[$group]=array_values(array_unique(array_intersect($allowed,$rawGroup)));
    }
    $coverage['coverage_options']=$cleanOptions;
   }
   $textFields=[
    'aggregate_other_description'=>['input'=>'aggregate_other_description','max'=>180],
    'workers_compensation_other_text'=>['input'=>'workers_compensation_other_text','max'=>180],
    'deductible_retention_amount'=>['input'=>'deductible_retention_amount','max'=>30]
   ];
   foreach($textFields as $coverageKey=>$meta) {
    $presentKey=$meta['input'].'_present';
    if(array_key_exists($presentKey,$input)) {
     $value=trim((string)($input[$meta['input']]??''));
     if($coverageKey==='deductible_retention_amount') { $value=preg_replace('/[,$\s]/','',$value)??''; if($value!==''&&!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/',$value)) throw new \InvalidArgumentException('Deductible / retention amount must be a valid amount.'); }
     $coverage[$coverageKey]=$value===''?'':mb_substr($value,0,$meta['max']);
    }
   }
   if(array_key_exists('workers_compensation_excluded_present',$input)) {
    $excluded=trim((string)($input['workers_compensation_excluded']??''));
    if(!in_array($excluded,['','yes','no','na'],true)) throw new \InvalidArgumentException('Invalid workers compensation exclusion option.');
    if(!in_array('workers_compensation_employers_liability',$coverage['insurance_types']??[],true)) $excluded='';
    $coverage['workers_compensation_excluded']=$excluded;
   }
   if(array_key_exists('combined_single_limit_present',$input)) {
    $rawLimit=trim((string)($input['combined_single_limit']??''));
    $normalized=preg_replace('/[,$\\s]/','',$rawLimit)??'';
    if($normalized!==''&&!preg_match('/^\\d{1,12}(?:\\.\\d{1,2})?$/',$normalized)) {
     throw new \InvalidArgumentException('Combined Single Limit must be a valid amount, for example 1000000 or 1000000.00.');
    }
    if(!in_array('automobile_liability',$coverage['insurance_types']??[],true)) $normalized='';
    $coverage['combined_single_limit']=$normalized;
   }

   // Persist the Commercial General Liability policy details and six ACORD limits inside coverage_data.
   $cleanCoverageDate=static function($raw,string $label):string {
    $value=trim((string)($raw??''));
    if($value==='') return '';
    $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    if(!$date||$date->format('Y-m-d')!==$value) throw new \InvalidArgumentException($label.' must be a valid date.');
    return $value;
   };
   $cleanCoverageAmount=static function($raw,string $label):string {
    $value=trim((string)($raw??''));
    $normalized=preg_replace('/[,$\s]/','',$value)??'';
    if($normalized!==''&&!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/',$normalized)) throw new \InvalidArgumentException($label.' must be a valid amount (up to 12 digits and 2 decimals).');
    return $normalized;
   };
   $manualCoverageStatus=static function(string $type) use (&$coverage,$input):string {
    $rawStatuses=is_array($input['coverage_status']??null)?$input['coverage_status']:[];
    $raw=$rawStatuses[$type]??($coverage[$type]['status']??'active');
    $status=strtolower(trim((string)$raw));
    if(!in_array($status,['active','cancelled','pending'],true)) {
     throw new \InvalidArgumentException('Choose Active, Cancelled or Pending for each coverage. Expired is calculated automatically from its end date.');
    }
    return $status;
   };

   // Automobile Liability owns its own policy number and policy period.
   // Parent policy columns are now legacy-only and are never required for new records.
   if(in_array('automobile_liability',$coverage['insurance_types']??[],true)) {
    $autoData=is_array($coverage['automobile_liability']??null)?$coverage['automobile_liability']:[];
    $autoPolicyNumber=array_key_exists('automobile_liability_policy_number',$input)
     ? $input['automobile_liability_policy_number']
     : ($autoData['policy_number']??($input['policy_number']??($existingPolicy['policy_number']??'')));
    $autoEffectiveDate=array_key_exists('automobile_liability_effective_date',$input)
     ? $input['automobile_liability_effective_date']
     : ($autoData['effective_date']??($input['effective_date']??($existingPolicy['effective_date']??'')));
    $autoExpirationDate=array_key_exists('automobile_liability_expiration_date',$input)
     ? $input['automobile_liability_expiration_date']
     : ($autoData['expiration_date']??($input['expiration_date']??($existingPolicy['expiration_date']??'')));
    $autoData['policy_number']=mb_substr(trim((string)$autoPolicyNumber),0,100);
    $autoData['effective_date']=$cleanCoverageDate($autoEffectiveDate,'Automobile Liability start date');
    $autoData['expiration_date']=$cleanCoverageDate($autoExpirationDate,'Automobile Liability end date');
    $autoData['status']=$manualCoverageStatus('automobile_liability');
    $coverage['automobile_liability']=$autoData;
   }

   if(array_key_exists('cgl_data_present',$input)) {
    $limits=[];
    $limitFields=[
     'each_occurrence'=>'Each Occurrence',
     'damage_to_rented_premises'=>'Damage to Rented Premises',
     'medical_expense'=>'Medical Expense',
     'personal_advertising_injury'=>'Personal & Advertising Injury',
     'general_aggregate'=>'General Aggregate',
     'products_completed_operations_aggregate'=>'Products - Completed Operations Aggregate'
    ];
    foreach($limitFields as $field=>$label) {
     $limits[$field]=$cleanCoverageAmount($input['cgl_limit_'.$field]??'', 'Commercial General Liability — '.$label);
    }
    $coverage['commercial_general_liability']=[
     'policy_number'=>mb_substr(trim((string)($input['cgl_policy_number']??'')),0,100),
     'effective_date'=>$cleanCoverageDate($input['cgl_effective_date']??'', 'Commercial General Liability start date'),
     'expiration_date'=>$cleanCoverageDate($input['cgl_expiration_date']??'', 'Commercial General Liability end date'),
     'status'=>$manualCoverageStatus('commercial_general_liability'),
     'limits'=>$limits
    ];
   }

   if(array_key_exists('physical_damage_data_present',$input)) {
    $coverage['physical_damage']=[
     'policy_number'=>mb_substr(trim((string)($input['physical_damage_policy_number']??'')),0,100),
     'effective_date'=>$cleanCoverageDate($input['physical_damage_effective_date']??'', 'Physical Damage start date'),
     'expiration_date'=>$cleanCoverageDate($input['physical_damage_expiration_date']??'', 'Physical Damage end date'),
     'status'=>$manualCoverageStatus('physical_damage'),
     'amount'=>$cleanCoverageAmount($input['physical_damage_amount']??($coverage['physical_damage']['amount']??''), 'Physical Damage amount'),
     'description'=>mb_substr(trim((string)($input['physical_damage_description']??'')),0,250)
    ];
   }

   if(array_key_exists('motor_truck_cargo_data_present',$input)) {
    $coverage['motor_truck_cargo']=[
     'policy_number'=>mb_substr(trim((string)($input['motor_truck_cargo_policy_number']??'')),0,100),
     'effective_date'=>$cleanCoverageDate($input['motor_truck_cargo_effective_date']??'', 'Motor Truck Cargo start date'),
     'expiration_date'=>$cleanCoverageDate($input['motor_truck_cargo_expiration_date']??'', 'Motor Truck Cargo end date'),
     'status'=>$manualCoverageStatus('motor_truck_cargo'),
     'amount'=>$cleanCoverageAmount($input['motor_truck_cargo_amount']??($coverage['motor_truck_cargo']['amount']??''), 'Motor Truck Cargo amount'),
     'description'=>mb_substr(trim((string)($input['motor_truck_cargo_description']??'')),0,250)
    ];
   }

   $typeLabels=[
    'commercial_general_liability'=>'Commercial General Liability',
    'automobile_liability'=>'Automobile Liability',
    'physical_damage'=>'Physical Damage',
    'motor_truck_cargo'=>'Motor Truck Cargo',
    'umbrella_liability'=>'Umbrella Liability',
    'excess_liability'=>'Excess Liability',
    'workers_compensation_employers_liability'=>"Workers Compensation and Employers' Liability"
   ];
   $coverage['types_of_insurance_summary']=implode(', ',array_map(static fn(string $type):string=>$typeLabels[$type]??$type,$coverage['insurance_types']??[]));
   $optionLabels=[
    'claims_made'=>'Claims-Made','occur'=>'Occur','aggregate_policy'=>'Aggregate: Policy','aggregate_project'=>'Aggregate: Project','aggregate_location'=>'Aggregate: Location',
    'any_auto'=>'Any Auto','all_owned_autos'=>'All Owned Autos','hired_autos'=>'Hired Autos','scheduled_autos'=>'Scheduled Autos','non_owned_autos'=>'Non-Owned Autos',
    'deductible'=>'Deductible','retention'=>'Retention','per_statute'=>'Per Statute','other'=>'Other','excluded_yes'=>'Officer Excluded: Yes','excluded_no'=>'Officer Excluded: No','excluded_na'=>'Officer Excluded: N/A'
   ];
   $optionGroupLabels=[
    'commercial_general_liability'=>'Commercial General Liability',
    'automobile_liability'=>'Automobile Liability',
    'physical_damage'=>'Physical Damage',
    'motor_truck_cargo'=>'Motor Truck Cargo',
    'umbrella_liability'=>'Umbrella Liability',
    'excess_liability'=>'Excess Liability',
    'workers_compensation_employers_liability'=>"Workers Compensation and Employers' Liability"
   ];
   $summary=[];
   foreach(($coverage['coverage_options']??[]) as $group=>$selectedOptions) {
    $labels=[];
    foreach((array)$selectedOptions as $option) if(isset($optionLabels[$option])) $labels[]=$optionLabels[$option];
    if($labels) $summary[]=($optionGroupLabels[$group]??$group).': '.implode(', ',$labels);
   }
   $coverage['coverage_options_summary']=implode('; ',$summary);
   $data['coverage_data']=json_encode($coverage,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
  }
  $table=$e['table'];
  if($id!==null) {
   if(!self::find($key,$id)) throw new \InvalidArgumentException('Record not found. Refresh the list and try again.');
   $sets=[]; foreach(array_keys($data) as $f)$sets[]='`'.$f.'`=:'.$f; $data['id']=$id;
   $q=\db()->prepare('UPDATE `'.$table.'` SET '.implode(',',$sets).' WHERE id=:id'); $q->execute($data);
   \audit('update',$table,$id,'Updated '.$e['label'].' record'); return $id;
  }
  $data['created_by']=$actorId; $cols=array_keys($data); $quoted=array_map(static fn($c)=>'`'.$c.'`',$cols); $params=array_map(static fn($c)=>':'.$c,$cols);
  $q=\db()->prepare('INSERT INTO `'.$table.'`('.implode(',',$quoted).') VALUES('.implode(',',$params).')'); $q->execute($data); $new=(int)\db()->lastInsertId();
  \audit('create',$table,$new,'Created '.$e['label'].' record'); return $new;
 }
 public static function delete(string $key,int $id):void { $e=self::entity($key); $q=\db()->prepare('DELETE FROM `'.$e['table'].'` WHERE id=:id'); $q->execute(['id'=>$id]); \audit('delete',$e['table'],$id,'Deleted '.$e['label'].' record'); }
}
