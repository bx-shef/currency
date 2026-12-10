<?php declare(strict_types=1);

namespace Bitrix\Main\ORM\Data
{
	/** Минимальный адаптер таблицы для проверки установки и чтения REST. */
	abstract class DataManager
	{
		public static array $rows = [];

		public static function getEntity(): object
		{
			return new class {
				public function createDbTable(): void
				{
					\Bitrix\Main\Application::getConnection()->exists = true;
				}
			};
		}

		public static function getByPrimary(string $day): object
		{
			return new class(self::$rows[$day] ?? false) {
				public function __construct(private mixed $row) {}
				public function fetch(): mixed { return $this->row; }
			};
		}
	}
}

namespace
{
	trait CbrTestAgent
	{
		public static array $cbrAgents = [];
		public static function GetList(array $order, array $filter): object
		{
			return new class(isset(self::$cbrAgents[$filter['NAME']])) {
				public function __construct(private bool $found) {}
				public function Fetch(): bool { return $this->found; }
			};
		}
		public static function AddAgent(string $name, string $module, string $periodic, int $interval): int
		{
			self::$cbrAgents[$name] = $interval;
			return 1;
		}
	}
}
