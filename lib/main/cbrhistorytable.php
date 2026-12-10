<?php declare(strict_types=1);

namespace Shef\Currency\Main;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/** Атомарный снимок котировок на запрошенный календарный день. */
final class CbrHistoryTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_shef_currency_cbr_history';
	}

	public static function getMap(): array
	{
		return [
			(new StringField('DAY_KEY'))->configureSize(10)->configurePrimary(),
			(new StringField('RATE_DAY'))->configureSize(10)->configureRequired(),
			(new TextField('QUOTES'))->configureRequired(),
		];
	}

	public static function saveSnapshot(string $day, array $snapshot): void
	{
		$db = static::getEntity()->getConnection();
		$values = ['RATE_DAY' => $snapshot['day'], 'QUOTES' => json_encode($snapshot['quotes'], JSON_THROW_ON_ERROR)];
		[$sql] = $db->getSqlHelper()->prepareMerge(static::getTableName(), ['DAY_KEY'], ['DAY_KEY' => $day] + $values, $values);
		$db->queryExecute($sql);
	}
}
