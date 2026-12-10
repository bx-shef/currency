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
				public function getConnection(): object
				{
					return new class {
						public function getSqlHelper(): object { return $this; }
						public function prepareMerge(string $table, array $keys, array $insert, array $update): array
						{
							if($keys !== ['DAY_KEY'] || $update !== array_diff_key($insert, ['DAY_KEY' => true]))
							{
								throw new \LogicException('Некорректный ключ обновления');
							}
							return [json_encode($insert, JSON_THROW_ON_ERROR)];
						}
						public function queryExecute(string $command): void
						{
							$row = json_decode($command, true, 512, JSON_THROW_ON_ERROR);
							DataManager::$rows[$row['DAY_KEY']] = $row;
						}
					};
				}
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
			return new class(isset(self::$cbrAgents[$filter['=NAME']])) {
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
