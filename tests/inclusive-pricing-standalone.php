<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';

use Illuminate\Container\Container;
use Modules\Cleaning\Services\CleaningV3CashSettlementBasis as Basis;
use Modules\Cleaning\Services\CleaningV3CashSettlementCalculator as Calculator;
use Modules\Cleaning\Services\CleaningV3LiveExtensionPricing as Extension;
use Modules\Cleaning\Services\CleaningV3ConfirmedVisitPrice as Confirmed;

Container::setInstance(new Container);
function eq(mixed $actual, mixed $expected, string $label): void {
    if ($actual !== $expected) { throw new RuntimeException($label.': '.var_export($actual,true).' != '.var_export($expected,true)); }
    echo "PASS ".$label.PHP_EOL;
}
$policy = ['version'=>1, 'inclusiveCommission'=>true, 'commissionType'=>'percent', 'commission'=>'25.00',
    'supervisorHourlyRate'=>'200.00', 'supervisorHourlyCompensation'=>'150.00', 'couponCommissionCapped'=>true];
$row = ['occurrenceKey'=>'a','appointmentKey'=>'x','pricedWorkers'=>1,'baseAmountSyp'=>'400.00','addonsAmountSyp'=>'0.00',
    'equipmentAmountSyp'=>'0.00','supervisorAmountSyp'=>'0.00','minimumTopUpSyp'=>'0.00','travelAmountSyp'=>'0.00',
    'eligibleBeforeDiscountSyp'=>'400.00','discountAmountSyp'=>'0.00','additionalWorkerFeeSyp'=>'0.00','totalAmountSyp'=>'400.00'];
$visit = ['billingMode'=>'hourly','plannedMinutes'=>60,'materialAmountSyp'=>'0.00','eventRateSyp'=>'400.00','eventRateMinutes'=>60];
$snap = ['commercialReview'=>['visits'=>[$row]],'settlementBasis'=>[...$policy,'visits'=>['a'=>$visit]]];
$c = (new Calculator)->calculate($snap,'a',3600,[['workerId'=>1,'activeSeconds'=>3600]]);
eq($c['totalDueSyp'],'400.00','single hour customer gross');
eq($c['workerPayables'][0]['grossPayableSyp'],'400.00','existing gross worker settlement');
eq($c['workerPayables'][0]['commissionReceivableSyp'],'100.00','single administration deduction');
eq(Basis::cents($c['workerPayables'][0]['grossPayableSyp'])-Basis::cents($c['workerPayables'][0]['commissionReceivableSyp']),30000,'single worker net 300');
eq((new Extension)->revise($snap,'a',30)['additionalAmountSyp'],'200.00','hourly extension');
$row = [...$row,'pricedWorkers'=>2,'baseAmountSyp'=>'800.00','addonsAmountSyp'=>'150.00','supervisorAmountSyp'=>'200.00',
    'eligibleBeforeDiscountSyp'=>'1150.00','additionalWorkerFeeSyp'=>'150000.00','totalAmountSyp'=>'151150.00'];
$visit = [...$visit,'billingMode'=>'task','materialAmountSyp'=>'100.00','eventRateSyp'=>null,'eventRateMinutes'=>null];
$snap = ['commercialReview'=>['visits'=>[$row]],'settlementBasis'=>[...$policy,'visits'=>['a'=>$visit]]];
$c = (new Calculator)->calculate($snap,'a',3600,[['workerId'=>1,'activeSeconds'=>3600],['workerId'=>2,'activeSeconds'=>3600]],3600);
eq($c['totalDueSyp'],'151150.00','team gross excludes commission surcharge');
eq($c['commissionReceivableSyp'],'212.50','materials excluded from worker commission');
eq($c['supervisorPayableSyp'],'150.00','supervisor net once');
eq((new Confirmed)->obligations($snap,$row,$visit)['supervisorObligationSyp'],'150.00','funding supervisor matches');
$ext=(new Extension)->revise($snap,'a',30);
eq($ext['additionalAmountSyp'],'100.00','supervisor-only extension');
eq($ext['supervisorObligationSyp'],'225.00','supervisor extension net');
eq($ext['row']['baseAmountSyp'],'800.00','fixed task base unchanged');
eq($ext['row']['supervisorAmountSyp'],'300.00','extension supervision gross');
eq(Basis::inclusiveCommissionCents(1,10000),1,'100 percent does not exceed gross');
eq(Basis::inclusiveCommissionCents(40000,0),0,'zero percent');
eq(Basis::commissionForGrossPrefix(3, 2, 3),2,'cumulative commission conserves cents');
eq(Basis::commissionForGrossPrefix(3, 2, 0),0,'zero gross prefix has no debt');
echo "All standalone checks passed.".PHP_EOL;
