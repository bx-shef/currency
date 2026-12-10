<?php

/**
 * Заглушка модуля rest: только исключение, которое бросает Rest\Service.
 *
 * Конструктор и getErrorCode() — как у ядра (rest/lib/restexception.php, сверено с коробкой
 * 2026-12-08): код ошибки строкой, статус HTTP строкой.
 */

namespace
{
	class CCrmCurrency
	{
		public static bool $canRead = true;
		public static function CheckReadPermission(int $id): bool { return self::$canRead; }
	}
}

namespace Bitrix\Rest
{
	if(!class_exists(RestException::class))
	{
		class RestException extends \Exception
		{
			protected string $status;
			protected string $error_code;

			public function __construct($message, $code = '', $status = 0, ?\Exception $previous = null)
			{
				$this->status = (string)$status;
				$this->error_code = (string)$code;
				parent::__construct((string)$message, (int)$code, $previous);
			}

			public function getErrorCode(): string
			{
				return $this->error_code;
			}

			public function getStatus(): string
			{
				return $this->status;
			}
		}
	}
}
