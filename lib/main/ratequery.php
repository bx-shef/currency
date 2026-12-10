<?php declare(strict_types=1);

namespace Shef\Currency\Main;

/**
 * Курс валюты на дату — разбор запроса и расчёт, без ядра.
 *
 * Зовёт REST-метод Rest\Service::rate(): приложение (импорт выписок) пересчитывает
 * поступление в валюту сделки по курсу на дату поступления. Курсы — те, что модуль
 * пишет в «Валюты»; здесь только правило, данные достаёт Rest\Service.
 *
 * Курс в таблице «Валюты» — к базовой валюте за RATE_CNT единиц (RUB: 3,66 BYN за 100).
 * Курс FROM → TO за единицу = (RATE_from / RATE_CNT_from) / (RATE_to / RATE_CNT_to).
 */
final class RateQuery
{
	/** Знаков в курсе за единицу: RUB → BYN — 0,0366, четырёх не хватает. */
	public const RATE_PRECISION = 6;
	/** Знаков в пересчитанной сумме. */
	public const AMOUNT_PRECISION = 2;

	/**
	 * Строгий разбор параметров REST: ключи в любом регистре.
	 *
	 * @param array<string, mixed> $params
	 * @return array{FROM: string, TO: string, DATE: string, AMOUNT: ?float}
	 * @throws \InvalidArgumentException текст — для ответа REST
	 */
	public static function parse(array $params): array
	{
		$params = array_change_key_case($params, CASE_UPPER);

		$result = [];
		foreach(['FROM', 'TO'] as $key)
		{
			$value = is_string($params[$key] ?? null) ? strtoupper(trim($params[$key])) : '';
			if(1 !== preg_match('/^[A-Z]{3}$/', $value))
			{
				throw new \InvalidArgumentException($key.': нужен код валюты из трёх латинских букв');
			}
			$result[$key] = $value;
		}

		$date = is_string($params['DATE'] ?? null) ? trim($params['DATE']) : '';
		$parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
		if(false === $parsed || $parsed->format('Y-m-d') !== $date)
		{
			throw new \InvalidArgumentException('DATE: нужна дата в формате ГГГГ-ММ-ДД');
		}
		$result['DATE'] = $date;

		$result['AMOUNT'] = null;
		if(array_key_exists('AMOUNT', $params) && $params['AMOUNT'] !== null && $params['AMOUNT'] !== '')
		{
			$amount = $params['AMOUNT'];
			if(is_string($amount))
			{
				$amount = trim($amount);
			}
			if(!is_numeric($amount) || !is_finite((float)$amount))
			{
				throw new \InvalidArgumentException('AMOUNT: нужно число');
			}
			$result['AMOUNT'] = (float)$amount;
		}

		return $result;
	}

	/**
	 * Курс FROM → TO за единицу.
	 *
	 * @param array{RATE: float, RATE_CNT: int} $from курс FROM к базовой
	 * @param array{RATE: float, RATE_CNT: int} $to курс TO к базовой
	 * @throws \InvalidArgumentException курс или масштаб не больше нуля
	 */
	public static function cross(array $from, array $to): float
	{
		$perUnitFrom = self::perUnit($from);
		$perUnitTo = self::perUnit($to);

		return $perUnitFrom / $perUnitTo;
	}

	/** Сумма в валюте TO: от точного курса, а не от округлённого. */
	public static function convert(float $amount, float $rate): float
	{
		return round($amount * $rate, self::AMOUNT_PRECISION);
	}

	/** @param array{RATE: float, RATE_CNT: int} $row */
	private static function perUnit(array $row): float
	{
		$rate = (float)($row['RATE'] ?? 0);
		$count = (int)($row['RATE_CNT'] ?? 0);
		if($rate <= 0 || $count <= 0)
		{
			throw new \InvalidArgumentException('курс и масштаб должны быть больше нуля');
		}

		return $rate / $count;
	}
}
