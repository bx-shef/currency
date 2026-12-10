<?php declare(strict_types=1);

require_once __DIR__.'/stub/autoload.php';
require_once __DIR__.'/stub/cbr.php';
require_once __DIR__.'/stub/rest.php';
require_once __DIR__.'/assert.php';

use Shef\Currency\Sync\Cbr;
use Shef\Currency\Main\CbrHistoryTable;
use Shef\Currency\Rest\Service;

$xml = '<ValCurs Date="07.12.2024"><Valute><CharCode>EUR</CharCode><Nominal>1</Nominal><Value>106,3040</Value></Valute><Valute><CharCode>JPY</CharCode><Nominal>100</Nominal><Value>70,00</Value></Valute></ValCurs>';
$snapshot = Cbr::parse($xml, '2024-12-08');
Check::same('выходной сохраняет дату бюллетеня', $snapshot['day'], '2024-12-07');
CbrHistoryTable::$rows['2024-12-08'] = ['QUOTES' => json_encode($snapshot['quotes']), 'RATE_DAY' => $snapshot['day']];
$q = ['DATE' => '2024-12-08', 'FROM' => 'RUB', 'TO' => 'EUR', 'AMOUNT' => 53152];
Check::same('рублёвый платёж в EUR', Service::cbrRate($q)['RESULT'], 500.0);
Check::same('за 70 RUB по тестовому номиналу 100 JPY', Service::cbrRate(array_merge($q, ['TO' => 'JPY', 'AMOUNT' => 70]))['RESULT'], 100.0);
Check::throws('нет валюты', \Bitrix\Rest\RestException::class, fn() => Service::cbrRate(array_merge($q, ['TO' => 'XXX'])));
Check::throws('нет снимка', \Bitrix\Rest\RestException::class, fn() => Service::cbrRate(array_merge($q, ['DATE' => '2024-12-06'])));
Check::throws('будущий бюллетень', \UnexpectedValueException::class, fn() => Cbr::parse($xml, '2024-12-06'));
Check::throws('нулевой номинал', \UnexpectedValueException::class, fn() => Cbr::parse(str_replace('100</Nominal>', '0</Nominal>', $xml), '2024-12-07'));
Check::finish();
