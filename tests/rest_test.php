<?php declare(strict_types=1);

/**
 * Rest\Service — REST-метод crm.currency.sh.rate, курс на дату.
 *
 * Классы модуля настоящие; ядро, «Валюты» и rest — заглушки (tests/stub/currency.php,
 * tests/stub/rest.php). Таблица курсов — в памяти.
 *
 * Что держит:
 *
 * * курс — на дату поступления, а не текущий: ради этого метод и сделан — штатный
 *   crm.currency.* истории курсов не отдаёт;
 * * на дату курса нет (выходной) — берётся последний до неё, и в ответе видно, на какую
 *   дату он взят;
 * * курса нет ни на дату, ни раньше — ошибка, а не ноль и не текущий курс;
 * * неверные параметры — ошибка ERROR_ARGUMENT со статусом 400;
 * * метод только читает: в таблицу курсов не пишет;
 * * обработчик доставляется на портал, где модуль обновили заменой файлов, — один раз.
 */

$root = dirname(__DIR__);

require_once $root.'/tests/stub/autoload.php';
require_once $root.'/tests/stub/currency.php';
require_once $root.'/tests/stub/rest.php';
require_once $root.'/tests/assert.php';

use Bitrix\Currency\CurrencyRateTable;
use Bitrix\Main\EventManager;
use Bitrix\Rest\RestException;
use Shef\Currency\Rest\Service;

$given = static function(): void
{
	CurrencyRateTable::$rows = [];
	CurrencyRateTable::$queries = [];
	\Bitrix\Currency\CurrencyManager::$baseCurrency = 'BYN';
	\Bitrix\Main\Loader::$missing = [];
	// Пятница 05.12 и понедельник 08.12; на субботу 06.12 курсов нет.
	CurrencyRateTable::add('EUR', '2026-12-05', 3.3010, 1);
	CurrencyRateTable::add('RUB', '2026-12-05', 3.7000, 100);
	CurrencyRateTable::add('EUR', '2026-12-08', 3.2913, 1);
	CurrencyRateTable::add('RUB', '2026-12-08', 3.6600, 100);
};

$error = static function(array $params): array
{
	try
	{
		Service::rate($params);
	}
	catch(RestException $e)
	{
		return [$e->getErrorCode(), $e->getStatus()];
	}

	return [];
};

Check::group('описание для REST');

Check::same('метод в скоупе crm', Service::onRestServiceBuildDescription(), [
	'crm' => ['crm.currency.sh.rate' => [Service::class, 'rate'], 'crm.currency.sh.cbr.rate' => [Service::class, 'cbrRate']],
]);

Check::group('курс на дату');

$given();
Check::same('35 000 BYN в EUR на 08.12', Service::rate(['FROM' => 'BYN', 'TO' => 'EUR', 'DATE' => '2026-12-08', 'AMOUNT' => 35000]), [
	'FROM' => 'BYN',
	'TO' => 'EUR',
	'DATE' => '2026-12-08',
	'RATE' => 0.303831,
	'RATE_DATE_FROM' => null,
	'RATE_DATE_TO' => '2026-12-08',
	'AMOUNT' => 35000.0,
	'RESULT' => 10634.1,
]);

$given();
$rate = Service::rate(['FROM' => 'RUB', 'TO' => 'EUR', 'DATE' => '2026-12-05']);
Check::same('RUB в EUR на 05.12 — курсы 05.12, а не последние', [$rate['RATE'], $rate['RATE_DATE_FROM'], $rate['RATE_DATE_TO']], [0.011209, '2026-12-05', '2026-12-05']);
Check::same('без AMOUNT — без суммы', array_key_exists('RESULT', $rate), false);

Check::group('на дату курса нет — последний до неё');

$given();
$rate = Service::rate(['FROM' => 'EUR', 'TO' => 'BYN', 'DATE' => '2026-12-07']);
Check::same('воскресенье 07.12 — курс пятницы', [$rate['RATE'], $rate['RATE_DATE_FROM']], [3.301, '2026-12-05']);

Check::group('ошибки');

$given();
Check::same('курса нет ни на дату, ни раньше', $error(['FROM' => 'EUR', 'TO' => 'BYN', 'DATE' => '2026-12-04']), ['ERROR_RATE_NOT_FOUND', '404 Not Found']);
Check::same('валюта, которой на портале нет', $error(['FROM' => 'CNY', 'TO' => 'BYN', 'DATE' => '2026-12-08']), ['ERROR_RATE_NOT_FOUND', '404 Not Found']);
Check::same('дата не в формате', $error(['FROM' => 'EUR', 'TO' => 'BYN', 'DATE' => '08.12.2026']), ['ERROR_ARGUMENT', '400 Bad Request']);
Check::same('нет FROM', $error(['TO' => 'BYN', 'DATE' => '2026-12-08']), ['ERROR_ARGUMENT', '400 Bad Request']);

$given();
CurrencyRateTable::add('EUR', '2026-12-09', 0.0, 1);
$rate = Service::rate(['FROM' => 'EUR', 'TO' => 'BYN', 'DATE' => '2026-12-09']);
Check::same('нулевой курс на дату не берётся — берётся последний до неё', [$rate['RATE'], $rate['RATE_DATE_FROM']], [3.2913, '2026-12-08']);

$given();
CurrencyRateTable::add('EUR', '2026-12-06', 0.0, 1);
$rate = Service::rate(['FROM' => 'EUR', 'TO' => 'BYN', 'DATE' => '2026-12-07']);
Check::same('нулевой курс до даты тоже пропускается — берётся более ранний', [$rate['RATE'], $rate['RATE_DATE_FROM']], [3.301, '2026-12-05']);

$given();
\Bitrix\Main\Loader::$missing = ['currency'];
Check::same('«Валюты» не подключились', $error(['FROM' => 'EUR', 'TO' => 'BYN', 'DATE' => '2026-12-08']), ['ERROR_CORE', '500 Internal Server Error']);

Check::group('только чтение');

$given();
$before = CurrencyRateTable::$rows;
Service::rate(['FROM' => 'RUB', 'TO' => 'EUR', 'DATE' => '2026-12-07', 'AMOUNT' => 1000]);
Check::same('таблица курсов не изменилась', CurrencyRateTable::$rows, $before);

Check::group('обработчик при обновлении заменой файлов');

EventManager::$registered = [];
Service::ensureInstalled();
Service::ensureInstalled();
Check::same('ставится один раз', EventManager::$registered, [
	['rest', 'OnRestServiceBuildDescription', 'shef.currency', '\\'.Service::class, 'onRestServiceBuildDescription'],
]);

$given();
CurrencyRateTable::add('EUR', '2026-12-08', 106.304, 1, 'RUB');
CurrencyRateTable::add('EUR', '2026-12-09', 3.7, 0);
$q = ['FROM' => 'EUR', 'TO' => 'BYN', 'DATE' => '2026-12-09', 'AMOUNT' => 100];
Check::same('положительный номинал и нужная база', Service::rate($q)['RESULT'], 329.13);
Check::same('переполнение', $error(array_merge($q, ['AMOUNT' => 1e308])), ['ERROR_ARGUMENT', '400 Bad Request']);
Check::same('ноль внутри даты', $error(array_merge($q, ['DATE' => "2026-\0-09"])), ['ERROR_ARGUMENT', '400 Bad Request']);
CCrmCurrency::$canRead = false;
Check::same('запрет чтения CRM', $error($q), ['ACCESS_DENIED', '403 Forbidden']);
Check::finish();
