<?php declare(strict_types=1);

/**
 * Main\RateQuery — разбор запроса «курс на дату» и расчёт, без ядра.
 *
 * Что держит:
 *
 * * курс за единицу учитывает масштаб: RUB в «Валютах» — за 100, и без деления курс
 *   рубля вышел бы в сто раз больше;
 * * сумма считается от точного курса, а не от округлённого до 6 знаков;
 * * параметры разбираются строго: код валюты — три буквы, дата — существующая,
 *   ГГГГ-ММ-ДД; 2026-02-30 не превращается в 2 марта;
 * * курс или масштаб ноль — исключение, а не деление на ноль.
 */

$root = dirname(__DIR__);

require_once $root.'/tests/assert.php';
require_once $root.'/lib/main/ratequery.php';

use Shef\Currency\Main\RateQuery;

Check::group('разбор параметров');

Check::same('ключи и коды — в любом регистре', RateQuery::parse(['from' => 'byn', 'To' => ' eur ', 'DATE' => '2026-12-08']), [
	'FROM' => 'BYN',
	'TO' => 'EUR',
	'DATE' => '2026-12-08',
	'AMOUNT' => null,
]);
Check::same('сумма строкой', RateQuery::parse(['FROM' => 'BYN', 'TO' => 'EUR', 'DATE' => '2026-12-08', 'AMOUNT' => '35000.50'])['AMOUNT'], 35000.5);
Check::same('пустая сумма — не задана', RateQuery::parse(['FROM' => 'BYN', 'TO' => 'EUR', 'DATE' => '2026-12-08', 'AMOUNT' => ''])['AMOUNT'], null);

Check::throws('код валюты не из трёх букв', InvalidArgumentException::class, static fn() => RateQuery::parse(['FROM' => 'BYR1', 'TO' => 'EUR', 'DATE' => '2026-12-08']));
Check::throws('нет TO', InvalidArgumentException::class, static fn() => RateQuery::parse(['FROM' => 'BYN', 'DATE' => '2026-12-08']));
Check::throws('код массивом', InvalidArgumentException::class, static fn() => RateQuery::parse(['FROM' => ['BYN'], 'TO' => 'EUR', 'DATE' => '2026-12-08']));
Check::throws('несуществующая дата 2026-02-30', InvalidArgumentException::class, static fn() => RateQuery::parse(['FROM' => 'BYN', 'TO' => 'EUR', 'DATE' => '2026-02-30']));
Check::throws('дата в формате сайта', InvalidArgumentException::class, static fn() => RateQuery::parse(['FROM' => 'BYN', 'TO' => 'EUR', 'DATE' => '08.12.2026']));
Check::throws('сумма не число', InvalidArgumentException::class, static fn() => RateQuery::parse(['FROM' => 'BYN', 'TO' => 'EUR', 'DATE' => '2026-12-08', 'AMOUNT' => '35 000']));

Check::group('курс за единицу');

$byn = ['RATE' => 1.0, 'RATE_CNT' => 1];
$eur = ['RATE' => 3.2913, 'RATE_CNT' => 1];
$rub = ['RATE' => 3.66, 'RATE_CNT' => 100];

Check::same('EUR → BYN — курс как есть', RateQuery::cross($eur, $byn), 3.2913);
Check::same('RUB → BYN — с масштабом 100', round(RateQuery::cross($rub, $byn), 6), 0.0366);
Check::same('BYN → RUB — обратный', round(RateQuery::cross($byn, $rub), 6), 27.322404);
Check::same('RUB → EUR — через базовую', round(RateQuery::cross($rub, $eur), 6), 0.01112);
Check::throws('масштаб 0', InvalidArgumentException::class, static fn() => RateQuery::cross(['RATE' => 3.66, 'RATE_CNT' => 0], $byn));
Check::throws('курс 0', InvalidArgumentException::class, static fn() => RateQuery::cross($eur, ['RATE' => 0.0, 'RATE_CNT' => 1]));

Check::group('сумма');

// 35 000 BYN → EUR по 3,2913: от точного курса — 10634,10; от курса, округлённого
// до 6 знаков (0,303831), — 10634,09.
$rate = RateQuery::cross($byn, $eur);
Check::same('35 000 BYN в EUR — от точного курса', RateQuery::convert(35000.0, $rate), 10634.1);
Check::same('отрицательная (расход) — с тем же знаком', RateQuery::convert(-100.0, 3.2913), -329.13);

Check::finish();
