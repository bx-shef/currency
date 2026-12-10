# [`\Shef\Currency`] Программная часть

Классы и методы, на которые можно опираться из своего кода. Устройство —
в [module-structure.md](module-structure.md), настройка и разбор сбоев —
в [README](../README.md).

Подключение — как у любого модуля:

```php
\Bitrix\Main\Loader::includeModule('shef.currency');
```

## Курсы: запросить, посмотреть, записать

| метод | что делает |
|---|---|
| Sync\Agent::action | курсы на сегодня: то, что делает агент. Внешний вход агента — `process()` из `AAgent` shef.insync: `['debug' => 'Y']` — ошибки ещё и на экран, возвращает строку агента |
| Sync\Agent::sync | курсы на дату — в Б24. В данных — `date` и `written`: коды записанных валют |
| Sync\Agent::preview | то же без записи. В данных — `date`, `rates` (ответ банка) и `plan` (что было бы записано) |
| Sync\Agent::buildAgentsEntity | сущность агента; нет агента в `b_agent` — ставит выключенным, первый запуск — 00:20 следующих суток. `false` — только прочитать |
| Sync\Api::getRates | курсы НБ РБ на дату; нет курсов на дату — ошибка |

`sync()` и `preview()` — методы объекта:

```php
$agent = \Shef\Currency\Sync\Agent::getInstance();

$preview = $agent->preview(new \Bitrix\Main\Type\Date());
$written = $agent->sync((new \Bitrix\Main\Type\Date())->add('1D'));
```

Ошибка — в `Result`, текстом, тем же, что агент пишет в журнал событий
(тип `SH_PROBLEMS_SYNC`, источник `shef.currency`). Причины —
в навыке [shef-currency-rates](../.claude/skills/shef-currency-rates/SKILL.md).

## Правило записи — без ядра

| метод | что делает |
|---|---|
| Main\Rates::parseXml | разбор ответа `XmlExRates.aspx`: курсы по коду валюты; дата ответа не та — пусто; не XML — `UnexpectedValueException`; масштаб и курс больше `MAX_SCALE` / `MAX_RATE` — строка пропускается |
| Main\Rates::plan | что писать: валюты портала, коэффициент, масштаб, порог |
| Main\Rates::isChangeEnough | изменение курса за единицу не меньше порога, % |

`Main\Rates` не зовёт ни ядро, ни `Loc` — его можно звать откуда угодно,
хоть из своего отчёта. Пример целиком — [rates.php](../examples/rates.php).

## REST: курс на дату

С 2.2.0. Зачем: приложение (импорт выписок) пересчитывает поступление в валюту сделки по курсу
на дату поступления, а штатный `crm.currency.*` отдаёт только текущий курс — истории в нём нет
(`api-reference/crm/currency/` в документации REST). История лежит в таблице «Валюты», её пишет
этот модуль.

Метод `crm.currency.sh.rate`, скоуп `crm`:

| параметр | что это |
|---|---|
| `FROM`, `TO` | коды валют, три латинские буквы, регистр любой |
| `DATE` | дата, `ГГГГ-ММ-ДД` |
| `AMOUNT` | необязательно: сумма в `FROM` |

Ответ:

| поле | что это |
|---|---|
| `FROM`, `TO`, `DATE` | коды валют в верхнем регистре, дата как в запросе |
| `RATE` | сколько `TO` за одну единицу `FROM`, 6 знаков; масштаб «Валют» (RUB — за 100) уже учтён |
| `RATE_DATE_FROM`, `RATE_DATE_TO` | на какую дату взят курс каждой валюты; у базовой — `null` |
| `AMOUNT`, `RESULT` | только с `AMOUNT`: сумма и пересчёт в `TO`, 2 знака, от точного курса |

Курс — действующий на дату: на эту дату, иначе последний до неё (выходной — курс пятницы, это
видно по `RATE_DATE_*`). Дата позже последнего курса — тоже последний курс, без ошибки: сверяйте
`RATE_DATE_*` с `DATE`. Курс, поправленный руками в ноль, пропускается. Метод только читает: в НБ РБ
не ходит, в таблицу не пишет.

Сумму берите из `RESULT`, а не умножением на `RATE`: `RATE` округлён до 6 знаков, и у слабых валют
(курс порядка 0,00004) от него остаются две значащие цифры. `RESULT` считается от точного курса.

```
crm.currency.sh.rate {"FROM": "BYN", "TO": "EUR", "DATE": "2026-12-08", "AMOUNT": 35000}
→ {"FROM": "BYN", "TO": "EUR", "DATE": "2026-12-08", "RATE": 0.303831,
   "RATE_DATE_FROM": null, "RATE_DATE_TO": "2026-12-08", "AMOUNT": 35000, "RESULT": 10634.1}
```

Ошибки:

| код | статус | когда |
|---|---|---|
| `ERROR_ARGUMENT` | 400 | код валюты не из трёх букв, дата не `ГГГГ-ММ-ДД` или не существует, `AMOUNT` не число |
| `ERROR_RATE_NOT_FOUND` | 404 | у валюты нет курса ни на дату, ни раньше — в том числе валюты нет на портале |
| `ERROR_CORE` | 500 | модуль «Валюты» не подключился |

| метод | что делает |
|---|---|
| Rest\Service::rate | сам метод |
| Rest\Service::onRestServiceBuildDescription | `rest:OnRestServiceBuildDescription`: метод в скоупе `crm` |
| Rest\Service::ensureInstalled | обработчик — на портал, где модуль обновили заменой файлов; зовёт страница настроек |
| Main\RateQuery::parse | строгий разбор параметров; без ядра |
| Main\RateQuery::cross | курс за единицу между двумя курсами к базовой |
| Main\RateQuery::convert | сумма по курсу, 2 знака |

## Настройки

| метод | что возвращает |
|---|---|
| Main\Constants::getFactor | коэффициент из настроек, `1.0` — если не задан или испорчен |
| Main\Constants::getSizeChange | порог, %, `0` — если не задан или испорчен |
| Main\Constants::parseFactor | строгий разбор коэффициента: от `MIN_FACTOR` (1) до `MAX_FACTOR` (400) |
| Main\Constants::parseSizeChange | строгий разбор порога: целое от 0 до `MAX_SIZE_CHANGE` |
| Main\Constants::getModuleBaseCurrency | `BYN` |
| Main\Utils::checkBaseCurrency | базовая валюта портала — BYN? В данных — обе валюты |

Коды в `b_option`: `DEF_sizeChange`, `DEF_factor`, модуль `shef.currency`.

## Кнопка на странице курсов

| метод | что делает |
|---|---|
| Sync\Events::onAdminListDisplayHandler | `main:OnAdminListDisplay` — кнопка и итог последнего запроса |
| Sync\Events::onBeforePrologHandler | `main:OnBeforeProlog` — нажатие: права, `sessid`, запрос, переадресация с итогом |
| Sync\Events::canWrite | может ли текущий пользователь писать курсы: «W» и выше на `currency` |

Параметры адреса — константы `Sync\Events`: `PARAM_ACTION` (`getCurrency`),
`PARAM_TOMORROW` (`tomorrow`), `PARAM_RESULT` (`shefCurrencyResult`: `ok` —
записаны, `same` — записывать нечего, `fail` — не записаны).

## Курсы ЦБ РФ (2.3.0)

Отдельная таблица `b_shef_currency_cbr_history` хранит бюллетень на каждый запрошенный день с номиналами и датой действия курса. База котировки — RUB. Источник — [ежедневный XML Банка России](https://www.cbr.ru/development/SXML/). Агент проверяет текущий московский день каждый час. Для обновления заменой файлов администратор один раз открывает настройки модуля. Для пропущенной даты после подключения модуля вызовите `\Shef\Currency\Sync\Cbr::loadDay('2024-12-07');`. Повтор заменяет снимок за этот день. Обычное удаление модуля сохраняет историю. Для явной очистки передайте `savedata=N` в `UnInstallDB()`.

Метод `crm.currency.sh.cbr.rate` (скоуп `crm`) принимает `FROM`, `TO`, `DATE`, необязательный `AMOUNT`. В ответе `SOURCE=CBR`, `BASE=RUB`, `RATE` в единицах TO за одну FROM, даты котировок и `RESULT` при переданной сумме. Выходной использует официальный бюллетень, возвращённый банком для этого дня. Отсутствие снимка или валюты даёт `ERROR_RATE_NOT_FOUND`. REST читает локальную историю. Штатный `crm.currency.sh.rate` сохраняет прежний источник.
