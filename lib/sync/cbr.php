<?php declare(strict_types=1);

namespace Shef\Currency\Sync;

use Bitrix\Main\Application;
use Bitrix\Main\Web\HttpClient;
use Shef\Currency\Main\CbrHistoryTable;
use Shef\Currency\Main\Constants;

final class Cbr
{
	private const AGENT = '\\Shef\\Currency\\Sync\\Cbr::run();';

	public static function install(): void
	{
		$db = Application::getConnection();
		if(!$db->lock('shef_currency_cbr_install', 10))
		{
			throw new \RuntimeException('Схема истории курсов занята');
		}
		try
		{
			self::ensureStorageAndAgent($db);
		}
		finally
		{
			$db->unlock('shef_currency_cbr_install');
		}
	}

	private static function ensureStorageAndAgent(object $db): void
	{
		if(!$db->isTableExists(CbrHistoryTable::getTableName()))
		{
			CbrHistoryTable::getEntity()->createDbTable();
		}
		if(!\CAgent::GetList([], ['MODULE_ID' => Constants::MODULE_ID, '=NAME' => self::AGENT])->Fetch())
		{
			if(!\CAgent::AddAgent(self::AGENT, Constants::MODULE_ID, 'N', 3600))
			{
				throw new \RuntimeException('Не удалось зарегистрировать агент ЦБ РФ');
			}
		}
	}

	public static function uninstall(): void
	{
		$db = Application::getConnection();
		if($db->isTableExists(CbrHistoryTable::getTableName()))
		{
			$db->dropTable(CbrHistoryTable::getTableName());
		}
	}

	public static function run(): string
	{
		$day = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');
		try
		{
			if(!CbrHistoryTable::getByPrimary($day)->fetch())
			{
				self::loadDay($day);
			}
		}
		catch(\Throwable $e)
		{
			\CEventLog::Add(['SEVERITY' => 'ERROR', 'AUDIT_TYPE_ID' => 'CBR_LOAD', 'MODULE_ID' => Constants::MODULE_ID, 'DESCRIPTION' => $day.' '.$e->getMessage()]);
		}
		return self::AGENT;
	}

	/** Загрузка также доступна для пропущенного исторического дня. */
	public static function loadDay(string $day): void
	{
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('Europe/Moscow'));
		if(!$date || $date->format('Y-m-d') !== $day || $date > new \DateTimeImmutable('now'))
		{
			throw new \InvalidArgumentException('Некорректная дата загрузки');
		}
		$http = new HttpClient(['redirect' => false, 'socketTimeout' => 8, 'streamTimeout' => 10, 'bodyLengthMax' => 1048576]);
		$body = $http->get('https://www.cbr.ru/scripts/XML_daily.asp?date_req='.$date->format('d/m/Y'));
		if(!is_string($body) || $http->getStatus() !== 200)
		{
			throw new \RuntimeException('Банк России не вернул бюллетень');
		}
		CbrHistoryTable::saveSnapshot($day, self::parse($body, $day));
	}

	public static function parse(string $body, string $day): array
	{
		if(stripos($body, '<!DOCTYPE') !== false)
		{
			throw new \UnexpectedValueException('Недопустимый XML ЦБ РФ');
		}
		$xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		$raw = $xml === false ? '' : (string)$xml['Date'];
		$date = \DateTimeImmutable::createFromFormat('!d.m.Y', $raw);
		if(!$xml || $xml->getName() !== 'ValCurs' || !$date || $date->format('d.m.Y') !== $raw || $date->format('Y-m-d') > $day)
		{
			throw new \UnexpectedValueException('Некорректный бюллетень ЦБ РФ');
		}
		$quotes = [];
		foreach($xml->Valute as $row)
		{
			$code = (string)$row->CharCode;
			$value = str_replace(',', '.', (string)$row->Value);
			$count = (string)$row->Nominal;
			if(!preg_match('/^[A-Z]{3}$/D', $code) || isset($quotes[$code]) || !ctype_digit($count) || (int)$count < 1
				|| !preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $value) || (float)$value <= 0)
			{
				throw new \UnexpectedValueException('Некорректная котировка ЦБ РФ');
			}
			$quotes[$code] = ['RATE' => (float)$value, 'RATE_CNT' => (int)$count];
		}
		if(!$quotes)
		{
			throw new \UnexpectedValueException('Пустой бюллетень ЦБ РФ');
		}
		return ['day' => $date->format('Y-m-d'), 'quotes' => $quotes];
	}
}
