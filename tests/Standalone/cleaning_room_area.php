<?php

declare(strict_types=1);

// Run independently of Composer/Laravel: php tests/Standalone/cleaning_room_area.php
require __DIR__.'/../../Modules/Cleaning/app/Services/CleaningV3RoomAreaCalculator.php';

use Modules\Cleaning\Services\CleaningV3RoomAreaCalculator;

$c = new CleaningV3RoomAreaCalculator;
$checks = 0;
$eq = static function (mixed $actual, mixed $expected, string $name) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($name.': '.var_export($actual, true).' != '.var_export($expected, true));
    }
    $checks++;
};
$reject = static function (callable $action, string $name) use (&$checks): void {
    try {
        $action();
    } catch (DomainException) {
        $checks++;
        return;
    }
    throw new RuntimeException('Expected rejection: '.$name);
};
$bounds = ['small' => '10', 'medium' => '15', 'large' => '20'];
$rate = ['basePrice' => '20000', 'baseMinutes' => '60', 'extraPrice' => '800', 'extraMinutes' => '2'];
$property = ['general' => '20', 'regular' => null, 'deep' => '35', 'dirt' => ['medium' => '10']];
$price = static fn ($area, $p = null, $mode = 'regular', $r = null) => $c->calculate(
    $bounds, 'oversize', null, $area, $mode, 'medium', $r ?? $rate, $p ?? $property
);
foreach ([
    ['20.01', '0.01', '20008.00', '60.02', '26010.40'],
    ['30', '10.00', '28000.00', '80.00', '36400.00'],
    ['50', '30.00', '44000.00', '120.00', '57200.00'],
    ['60', '40.00', '52000.00', '140.00', '67600.00'],
    ['100', '80.00', '84000.00', '220.00', '109200.00'],
] as [$area, $extra, $base, $minutes, $amount]) {
    $out = $price($area);
    foreach (['extraSqm' => $extra, 'baseAmountSyp' => $base, 'effortMinutes' => $minutes, 'laborAmountSyp' => $amount] as $key => $expected) {
        $eq($out[$key], $expected, "$area $key");
    }
}
$eq(bcadd($price('50')['laborAmountSyp'], $price('50')['laborAmountSyp'], 2), '114400.00', 'two rooms');
$eq(bcadd($price('50')['effortMinutes'], $price('50')['effortMinutes'], 2), '240.00', 'two rooms effort');
$eq($price('٢٠٫٠١'), $price('20.01'), 'Arabic digits');
$eq($price('20,01'), $price('20.01'), 'decimal comma');
$eq($price('50', array_replace($property, ['regular' => '0']))['laborAmountSyp'], '48400.00', 'zero override');
$eq($price('50', null, 'deep', array_replace($rate, ['basePrice' => '36000']))['laborAmountSyp'], '87000.00', 'deep override');
$preset = $c->calculate($bounds, 'preset', 'large', null, 'regular', 'medium', ['basePrice' => '100000', 'baseMinutes' => '60'], $property);
$eq($preset['laborAmountSyp'], '130000.00', 'additive percentages');
$eq($preset['extraSqm'], '0.00', 'preset has no extra');
foreach (['20', '0', '-1', '20.001', 'NaN', '1e3', '20.01.2', '1,000.25', null, 50.01] as $bad) {
    $reject(fn () => $price($bad), 'invalid area');
}
$reject(fn () => $c->calculate($bounds, 'preset', 'large', '50', 'regular', 'medium', $rate, $property), 'two measurement modes');
$reject(fn () => $c->calculate($bounds, 'oversize', 'large', '50', 'regular', 'medium', $rate, $property), 'oversize with size');
$reject(fn () => $c->calculate(['small'=>'10','medium'=>'10','large'=>'20'], 'oversize', null, '50', 'regular', 'medium', $rate, $property), 'invalid bounds');
$reject(fn () => $price('50', null, 'regular', array_diff_key($rate, ['extraPrice'=>true])), 'missing rate');
$reject(fn () => $price('50', null, 'regular', array_replace($rate, ['extraMinutes'=>'-1'])), 'negative rate');
$reject(fn () => $price('50', array_replace($property, ['dirt'=>[]])), 'unknown dirt');
$eq($c->adjustEquipmentCount(0, '10'), 0, 'no equipment');
$eq($c->adjustEquipmentCount(1, '10'), 2, 'one equipment');
$eq($c->adjustEquipmentCount(2, '10'), 3, 'aggregate before ceil');
$eq($c->adjustEquipmentCount(4, '0'), 4, 'zero equipment change');
$eq($c->adjustMaterialQuantity('2', '25'), '2.5000', 'material quantity');
$eq($c->adjustMaterialQuantity('3.2', '25'), '4.0000', 'material aggregation');
$reject(fn () => $c->adjustEquipmentCount(-1, '10'), 'negative equipment');
$reject(fn () => $c->adjustMaterialQuantity('2', '-101'), 'invalid material reduction');

foreach (['10'=>'small', '10.01'=>'medium', '15'=>'medium', '15.01'=>'large', '20'=>'large', '20.01'=>'oversize'] as $area => $expected) {
    $eq($c->classifyArea($bounds, (string) $area), $expected, 'inclusive boundaries');
}
$eq($c->classifyArea(['small'=>'10','medium'=>'15','large'=>'55'], '50'), 'large', 'template requires re-review');
$reject(fn () => $c->classifyArea($bounds, '0'), 'zero area');
$eq($price('50', null, 'regular', array_replace($rate, ['extraMinutes'=>'2.01']))['laborAmountSyp'], '57200.00', 'time does not change labor');
$eq($price('50', null, 'regular', array_replace($rate, ['extraPrice'=>'801']))['effortMinutes'], '120.00', 'price does not change effort');
$eq($price('20.01', null, 'regular', array_replace($rate, ['extraMinutes'=>'0.01']))['effortMinutes'], '60.0001', 'preserve fractional effort');
$eq($c->adjustMaterialQuantity('0.0001', '0.01'), '0.00010001', 'preserve dispensing precision');

require __DIR__.'/../../Modules/Cleaning/app/Services/CleaningV3RoomMeasurementDraft.php';
$drafts = new \Modules\Cleaning\Services\CleaningV3RoomMeasurementDraft($c);
$components = ['kitchen'=>['bounds'=>$bounds, 'scopesByMode'=>['regular'=>['whole'], 'deep'=>['whole','floor','walls']]]];
$r1 = ['roomInstanceId'=>'k1','componentKey'=>'kitchen','measurementMode'=>'oversize','actualAreaSqm'=>'٥٠','cleaningMode'=>'regular','dirtLevelKey'=>'medium'];
$r2 = array_replace($r1, ['roomInstanceId'=>'k2','actualAreaSqm'=>'50.00']);
$normalize = static fn ($rooms) => $drafts->normalize($rooms, $components, ['medium']);
$normalized = $normalize([$r1,$r2]);
$eq(array_column($normalized,'actualAreaSqm'), ['50.00','50.00'], 'equal rooms preserved');
$eq(array_column($normalized,'roomInstanceId'), ['k1','k2'], 'identity preserved');
$eq($normalize([$r2])[0]['roomInstanceId'], 'k2', 'deletion preserves identity');
$presetRoom = array_replace(array_diff_key($r1,['actualAreaSqm'=>true]),['measurementMode'=>'preset','sizeKey'=>'medium']);
$eq($normalize([$presetRoom])[0]['sizeKey'],'medium','preset normalization');
$eq(array_key_exists('actualAreaSqm',$normalize([$presetRoom])[0]),false,'preset removes area');
$eq($normalize([array_replace($r1,['cleaningMode'=>'deep','scopeKeys'=>['walls','floor']])])[0]['scopeKeys'],['floor','walls'],'canonical scopes');
foreach ([
    [$r1,$r1],
    [array_replace($r1,['actualAreaSqm'=>'20'])],
    [array_replace($r1,['actualAreaSqm'=>50.0])],
    [array_replace($r1,['sizeKey'=>null])],
    [array_replace($presetRoom,['actualAreaSqm'=>null])],
    [array_replace($r1,['laborAmountSyp'=>'1'])],
    [array_replace($r1,['componentKey'=>'unknown'])],
    [array_replace($r1,['dirtLevelKey'=>'unknown'])],
    [array_replace($r1,['cleaningMode'=>'deep','scopeKeys'=>['whole','floor']])],
    [array_replace($r1,['cleaningMode'=>'deep','scopeKeys'=>['floor','floor']])],
    [array_replace($r1,['scopeKeys'=>['floor']])],
    array_fill(0,41,$r1),
] as $badRooms) {
    $reject(fn () => $normalize($badRooms), 'invalid room draft');
}

echo "PASS: $checks checks\n";
