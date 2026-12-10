<?php declare(strict_types=1);

namespace Shef\Currency\Rest;

use Bitrix\Currency;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\Date;
use Bitrix\Rest\RestException;
use Shef\Currency\Main\Constants;
use Shef\Currency\Main\RateQuery;

/**
 * REST-метод «курс валюты на дату» (2.2.0).
 *
 * Зачем: приложение импорта выписок пересчитывает поступление в валюту сделки по курсу на дату
 * поступления, а штатный REST (crm.currency.*) отдаёт только текущий курс — истории курсов в нём
 * нет. История лежит в таблице «Валюты», её пишет этот модуль.
 *
 * Курс — действующий на дату: на эту дату, иначе последний до неё (то же правило, что у порога
 * агента и у CCurrencyRates::ConvertCurrency). Метод только читает: курсов в НБ РБ не запрашивает
 * и в таблицу не пишет. Нет курса ни на дату, ни раньше — ошибка, а не ноль.
 *
 * Скоуп — crm: методы валют штатно там же (crm.currency.*), и приложению с этим скоупом не нужна
 * переустановка ради нового права.
 */
final class Service
{
	public const SCOPE = 'crm';
	public const METHOD = 'crm.currency.sh.rate';

	public const ERROR_ARGUMENT = 'ERROR_ARGUMENT';
	public const ERROR_RATE_NOT_FOUND = 'ERROR_RATE_NOT_FOUND';
	public const ERROR_CORE = 'ERROR_CORE';

	private static function requireReadAccess(): void
	{
		if(!Loader::includeModule('crm') || !\CCrmCurrency::CheckReadPermission(0))
		{
			throw new RestException('Нет права чтения валют CRM', 'ACCESS_DENIED', '403 Forbidden');
		}
	}

	private const STATUS_WRONG_REQUEST = '400 Bad Request';
	private const STATUS_NOT_FOUND = '404 Not Found';
	private const STATUS_INTERNAL = '500 Internal Server Error';

	/** rest:OnRestServiceBuildDescription */
	public static function onRestServiceBuildDescription(): array
	{
		return [
			self::SCOPE => [
				self::METHOD => [self::class, 'rate'],
				'crm.currency.sh.cbr.rate' => [self::class, 'cbrRate'],
			],
		];
	}

	/**
	 * crm.currency.sh.rate — FROM, TO, DATE (ГГГГ-ММ-ДД), AMOUNT (необязательно).
	 *
	 * Ответ: FROM, TO, DATE — как спросили; RATE — сколько TO за одну единицу FROM, 6 знаков;
	 * RATE_DATE_FROM и RATE_DATE_TO — на какую дату взят курс каждой валюты (у базовой — null);
	 * AMOUNT и RESULT — сумма и пересчёт в TO, 2 знака, только если AMOUNT передан.
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 * @throws RestException
	 */
	public static function rate(array $params, mixed $nav = null, mixed $server = null): array
	{
		try
		{
			self::requireReadAccess();
			$query = RateQuery::parse($params);
		}
		catch(\InvalidArgumentException $e)
		{
			throw new RestException($e->getMessage(), self::ERROR_ARGUMENT, self::STATUS_WRONG_REQUEST);
		}

		if(!Loader::includeModule('currency'))
		{
			throw new RestException('модуль «Валюты» не подключился', self::ERROR_CORE, self::STATUS_INTERNAL);
		}

		$date = new Date($query['DATE'], 'Y-m-d');
		$base = (string)Currency\CurrencyManager::getBaseCurrency();
		$from = self::actualRate($query['FROM'], $base, $date);
		$to = self::actualRate($query['TO'], $base, $date);

		$rate = RateQuery::cross($from, $to);

		$result = [
			'FROM' => $query['FROM'],
			'TO' => $query['TO'],
			'DATE' => $query['DATE'],
			'RATE' => round($rate, RateQuery::RATE_PRECISION),
			'RATE_DATE_FROM' => $from['DATE'],
			'RATE_DATE_TO' => $to['DATE'],
		];
		if(null !== $query['AMOUNT'])
		{
			$result['AMOUNT'] = $query['AMOUNT'];
			$result['RESULT'] = self::convertedAmount($query['AMOUNT'], $rate);
		}

		return $result;
	}

	public static function cbrRate(array $params, mixed $nav = null, mixed $server = null): array
	{
		try
		{
			self::requireReadAccess();
			$q = RateQuery::parse($params);
		}
		catch(\InvalidArgumentException $e)
		{
			throw new RestException($e->getMessage(), self::ERROR_ARGUMENT, self::STATUS_WRONG_REQUEST);
		}
		if(!\Bitrix\Main\Application::getConnection()->isTableExists(\Shef\Currency\Main\CbrHistoryTable::getTableName()))
		{
			throw new RestException('Обновите схему в настройках shef.currency', self::ERROR_CORE, self::STATUS_INTERNAL);
		}
		$row = \Shef\Currency\Main\CbrHistoryTable::getByPrimary($q['DATE'])->fetch();
		$quotes = $row ? json_decode($row['QUOTES'], true, 512, JSON_THROW_ON_ERROR) : [];
		$quotes['RUB'] = ['RATE' => 1.0, 'RATE_CNT' => 1];
		if(!$row || !isset($quotes[$q['FROM']], $quotes[$q['TO']]))
		{
			throw new RestException('Нет котировки ЦБ РФ за запрошенный день', self::ERROR_RATE_NOT_FOUND, self::STATUS_NOT_FOUND);
		}
		$rate = RateQuery::cross($quotes[$q['FROM']], $quotes[$q['TO']]);
		$result = ['SOURCE' => 'CBR', 'BASE' => 'RUB', 'DATE' => $q['DATE'], 'FROM' => $q['FROM'], 'TO' => $q['TO'],
			'RATE' => $rate, 'RATE_DATE_FROM' => $q['FROM'] === 'RUB' ? null : $row['RATE_DAY'],
			'RATE_DATE_TO' => $q['TO'] === 'RUB' ? null : $row['RATE_DAY']];
		if($q['AMOUNT'] !== null)
		{
			$result['AMOUNT'] = $q['AMOUNT'];
			$result['RESULT'] = self::convertedAmount($q['AMOUNT'], $rate);
		}
		return $result;
	}

	private static function convertedAmount(float $amount, float $rate): float
	{
		$value = RateQuery::convert($amount, $rate);
		if(!is_finite($value))
		{
			throw new RestException('AMOUNT выходит за пределы пересчёта', self::ERROR_ARGUMENT, self::STATUS_WRONG_REQUEST);
		}
		return $value;
	}

	/**
	 * Обработчик REST на портале, где модуль обновили заменой файлов: установщик не запускался,
	 * а обработчик ставит только он. Зовёт страница настроек, как Main\Sign::ensureInstalled().
	 */
	public static function ensureInstalled(): void
	{
		$em = \Bitrix\Main\EventManager::getInstance();
		foreach($em->findEventHandlers('rest', 'OnRestServiceBuildDescription') as $handler)
		{
			if(($handler['TO_MODULE_ID'] ?? '') === Constants::MODULE_ID)
			{
				return;
			}
		}
		$em->registerEventHandlerCompatible('rest', 'OnRestServiceBuildDescription', Constants::MODULE_ID, '\\'.self::class, 'onRestServiceBuildDescription');
	}

	/**
	 * Курс валюты к базовой, действующий на дату.
	 *
	 * @return array{RATE: float, RATE_CNT: int, DATE: ?string}
	 * @throws RestException курса нет ни на дату, ни раньше
	 */
	private static function actualRate(string $currency, string $base, Date $date): array
	{
		if($currency === $base)
		{
			return ['RATE' => 1.0, 'RATE_CNT' => 1, 'DATE' => null];
		}

		foreach(['=DATE_RATE', '<DATE_RATE'] as $filter)
		{
			$row = Currency\CurrencyRateTable::getList([
				'select' => ['DATE_RATE', 'RATE', 'RATE_CNT'],
				'filter' => [
					'=CURRENCY' => $currency,
					'=BASE_CURRENCY' => $base,
					'>RATE_CNT' => 0,
					$filter => $date,
					// Курс, поправленный руками в ноль, пропускается — берётся следующий до даты.
					'>RATE' => 0,
				],
				'order' => [
					'DATE_RATE' => 'DESC',
					'ID' => 'DESC',
				],
				'limit' => 1,
			])->fetch();

			if(is_array($row) && (float)$row['RATE'] > 0 && (int)$row['RATE_CNT'] > 0)
			{
				$rateDate = $row['DATE_RATE'];

				return [
					'RATE' => (float)$row['RATE'],
					'RATE_CNT' => (int)$row['RATE_CNT'],
					'DATE' => $rateDate instanceof Date ? $rateDate->format('Y-m-d') : (string)$rateDate,
				];
			}
		}

		throw new RestException(
			'нет курса '.$currency.' на '.$date->format('Y-m-d').' и раньше',
			self::ERROR_RATE_NOT_FOUND,
			self::STATUS_NOT_FOUND
		);
	}
}
