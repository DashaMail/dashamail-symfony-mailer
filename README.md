# DashaMail для Symfony Mailer

SDK для [DashaMail REST API v2](https://dashamail.ru/api/) с нативным транспортом [Symfony Mailer](https://symfony.com/doc/current/mailer.html). Пакет содержит полный клиент REST API (177 операций), отправку писем через DSN, необязательную обработку транзакционных вебхуков и строгую расшифровку ошибок.

[Все методы клиента](ENDPOINTS.md) · [Изменения](CHANGELOG.md) · [Выпуск](RELEASE.md)

## Возможности

- Транспорт Symfony Mailer с DSN `dashamail+api://` (или коротким `dashamail://`).
- HTML и текстовые письма, Cc, Bcc, Reply-To, обычные и встроенные изображения, заголовки, `Message-ID`.
- Параметры DashaMail (`campaign_id`, `delivery_time`, `domain`, `maxattempts` и другие) через заголовки `X-Dashamail-*`.
- Автоматическая регистрация транспорта, REST-клиента и обработчика вебхуков бандлом Symfony.
- Все 177 операций официального OpenAPI 3.1: базы, подписчики, сегменты, рассылки, автоматизации, шаблоны, отчёты, транзакционные письма, аккаунт, диалоги, входящие, изображения, сайты и виджеты.
- Ошибки с HTTP-статусом, кодом DashaMail, `Retry-After` и требуемой областью прав.
- Повторы только безопасных GET-запросов; POST, отправка писем и остальные изменения никогда не повторяются автоматически.
- Необязательное преобразование вебхуков в события Symfony RemoteEvent с проверкой подписи.

Требования: PHP 8.1+, Symfony 6.4, 7.x или 8.x, расширения `ctype`, `filter`, `json` и `mbstring`, Composer 2. Для использования `DashaMailBundle` требуется `symfony/framework-bundle` (в Symfony-приложении он уже установлен и присутствует в `suggest`).

## Установка

```sh
composer require dashamail/symfony-mailer
```

Примеры для отдельного запуска: [examples/send.php](examples/send.php) и [examples/balance.php](examples/balance.php).

Пакет является Symfony-бандлом. Рецепт Flex в него не входит, поэтому добавьте бандл в приложение:

```php
// config/bundles.php
return [
    // ...
    DashaMail\SymfonyMailer\DashaMailBundle::class => ['all' => true],
];
```

Бандл регистрирует:

- фабрику транспорта с тегом `mailer.transport_factory`;
- сервис `DashaMail\SymfonyMailer\DashaMailClient` (и интерфейс `DashaMailClientInterface`);
- сервисы `dashamail.webhook.request_parser` и `dashamail.webhook.payload_converter`, если установлены `symfony/webhook` и `symfony/remote-event`.

## Почтовый транспорт

Укажите DSN в окружении. Ключ API выдаётся в личном кабинете DashaMail; отправитель должен быть подтверждён в аккаунте.

```dotenv
# .env.local
MAILER_DSN=dashamail+api://YOUR_API_KEY@default
DASHAMAIL_API_KEY=YOUR_API_KEY
```

```yaml
# config/packages/mailer.yaml
framework:
    mailer:
        dsn: '%env(MAILER_DSN)%'
```

Если ключ содержит `@`, `:`, `/`, `?`, `#` или `%`, закодируйте его для DSN через `rawurlencode()`. Не помещайте настоящий ключ в репозиторий.

Поддерживаются два DSN:

| DSN | Назначение |
| --- | --- |
| `dashamail+api://KEY@default` | Транзакционная отправка через REST API v2 |
| `dashamail://KEY@default` | То же самое, короткая запись |

Параметры DSN:

| Параметр | По умолчанию | Описание |
| --- | ---: | --- |
| `timeout` | `30` | Общий таймаут запроса в секундах |
| `connect_timeout` | `8` | Таймаут установки соединения в секундах (применяется с symfony/http-client 8.1+) |
| `read_retries` | `0` | Число дополнительных попыток только для GET, от 0 до 3 |
| `base_uri` | адрес API | Полный URL REST API v2, включая `/v2` |

Параметры передаются в строке запроса DSN, например:

```dotenv
MAILER_DSN=dashamail+api://YOUR_API_KEY@default?timeout=45&connect_timeout=10&read_retries=1
```

Отдельный `connect_timeout` передаётся в `symfony/http-client` как `max_connect_duration` только начиная с версии 8.1. На Symfony 6.4, 7.x и 8.0 этот параметр не влияет на запрос: действует общий `timeout`. Пакет проверен на Symfony 8.2.2 с работающим `connect_timeout`; на Symfony 6.4.53 и 7.4.27 проверена совместимость пакета без этой опции.

Если указать вместо `default` другой хост, транспорт будет использовать `https://ХОСТ[:ПОРТ]/v2`. Для локального совместимого сервера можно задать `base_uri`, в том числе HTTP для loopback-адреса; это предназначено для тестов. Значение `base_uri` в DSN при необходимости кодируется через `rawurlencode()`.

### Отправка письма

```php
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class OrderMailer
{
    public function __construct(private readonly MailerInterface $mailer)
    {
    }

    public function sendReceipt(string $recipient): void
    {
        $email = (new Email())
            ->from(new Address('shop@example.org', 'Магазин'))
            ->to($recipient)
            ->replyTo('support@example.org')
            ->subject('Заказ №1042 оплачен')
            ->text('Заказ №1042 оплачен.')
            ->html('<p>Заказ <strong>№1042</strong> оплачен.</p>')
            ->attachFromPath('/path/to/receipt.pdf', 'receipt.pdf', 'application/pdf');

        $this->mailer->send($email);
    }
}
```

Поддерживаются:

- текстовое и HTML-тело (строки или потоки), с приведением объявленной кодировки к UTF-8;
- один адрес `From`; при его отсутствии используется `Sender`, затем отправитель envelope;
- получатели `To`, `Cc` и `Bcc`, `Reply-To` и произвольные обычные заголовки;
- вложения и встроенные изображения (`embed()`, `embedFromPath()`, `cid:` в HTML);
- `Message-ID` письма: он передаётся в REST-поле `message_id`, а полученный `transaction_id` записывается в `SentMessage::getMessageId()`.

Envelope является источником фактических получателей. Если вы переопределили envelope (например, на тестовый адрес), письмо уйдёт только адресатам из envelope; Cc/Bcc, которых там нет, будут исключены. Оставшиеся адресаты envelope образуют `To`. API требует хотя бы один `To`, поэтому письмо только с `Bcc` без видимого получателя отклоняется до отправки. Адрес `Return-Path` не заменяет видимого отправителя.

В REST API v2 DashaMail нет отдельного поля для envelope sender или `Return-Path`. Если `From` задан, он становится `from_email`; `Sender`, `Return-Path` и `framework.mailer.envelope.sender` не подменяют видимого отправителя. Без `From` используется `Sender`, затем отправитель envelope. Дату отправки назначает DashaMail: явный заголовок `Date` не передаётся.

Ограничения вложений: суммарный декодированный размер не больше 5 МиБ, имена `.php` и `.exe` запрещены, для встроенных изображений допустимы PNG, GIF и JPEG. Проверка выполняется до запроса.

### Идентификатор отправки

При использовании `MailerInterface` удобно подписаться на `Symfony\Component\Mailer\Event\SentMessageEvent` и сохранить `$event->getMessage()->getMessageId()`. Если нужен прямой результат отправки, используйте транспорт:

```php
use Symfony\Component\Mailer\Transport\TransportInterface;

/** @var TransportInterface $transport */
$sent = $transport->send($email);
$transactionId = $sent?->getMessageId();
```

`transaction_id` подтверждает, что DashaMail принял письмо в обработку; доставка происходит асинхронно. Проверяйте её через `DashaMailClient::checkMessage($transactionId)` и журнал `getLog()`. При таймауте или сетевой ошибке ищите письмо по сохранённому `message_id` перед повторной отправкой: автоматического повтора POST нет, а повторная отправка может создать дубль.

В первые секунды после отправки `checkMessage()` может вернуть `404` с кодом DashaMail `4`: запись о доставке ещё не сформирована. Повторите чтение позже.

### Параметры письма через заголовки

Заголовки `X-Dashamail-*` из таблицы не отправляются как обычные заголовки, а преобразуются в поля запроса `POST /transactional/messages`.

| Заголовок | Поле API | Значение |
| --- | --- | --- |
| `X-Dashamail-Campaign-Id` | `campaign_id` | Непустая строка |
| `X-Dashamail-Delivery-Time` | `delivery_time` | Unix-время, целое больше нуля |
| `X-Dashamail-Domain` | `domain` | Домен отправки |
| `X-Dashamail-Stat-Domain` | `stat_domain` | Домен ссылок отслеживания |
| `X-Dashamail-Max-Delivery-Time` | `maxdelivertime` | `YYYY-MM-DD HH:MM:SS` в UTC |
| `X-Dashamail-Max-Attempts` | `maxattempts` | Целое больше нуля |
| `X-Dashamail-Ignore-Delivery-Policy` | `ignore_delivery_policy` | `1` или `false`; `false` опускает поле |
| `X-Dashamail-Smart-Host` | `smarthost` | Промежуточный SMTP-сервер |
| `X-Dashamail-Debug` | `debug` | Целое не меньше нуля |

```php
$email->getHeaders()
    ->addTextHeader('X-Dashamail-Campaign-Id', 'order-paid')
    ->addTextHeader('X-Dashamail-Max-Attempts', '5');
```

Заголовок `Message-ID` преобразуется в `message_id` (без угловых скобок). `Reply-To`, остальные пользовательские заголовки и, например, `X-Dashamail-Unsub-Ignore` передаются в JSON-объекте `headers`.

### Ошибки транспорта

Ошибка API приходит как `DashaMail\SymfonyMailer\Exception\DashaMailTransportException` — наследник `Symfony\Component\Mailer\Exception\TransportException`. Исходная причина доступна через `getPrevious()`:

```php
use DashaMail\SymfonyMailer\Exception\ApiException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

try {
    $mailer->send($email);
} catch (TransportExceptionInterface $error) {
    $api = $error->getPrevious();
    if ($api instanceof ApiException) {
        // $api->status, $api->apiCode, $api->getApiMessage(), $api->retryAfter,
        // $api->requiredScope, $api->details
    }
}
```

Текст исключения не содержит ключ API и тело письма. `ApiException::getMessage()` намеренно не включает сообщение сервера; оно доступно через `getApiMessage()` и может содержать данные, поэтому не логируйте его без необходимости. Исключение участвует в Symfony `failover(...)`. Через транспорт сетевые ошибки и некорректный ответ приходят как `DashaMailTransportException` с `ConnectionException` или `InvalidResponse` в `getPrevious()`. При прямом вызове `DashaMailClient` эти исключения выбрасываются напрямую.

## Клиент REST API v2

Если бандл подключён, клиент доступен для внедрения зависимостей:

```php
use DashaMail\SymfonyMailer\DashaMailClient;

final class ListReporter
{
    public function __construct(private readonly DashaMailClient $client)
    {
    }

    public function firstPage(): array
    {
        return $this->client->getLists(['limit' => 20, 'offset' => 0])->data;
    }
}
```

Ключ для этого сервиса по умолчанию берётся из `DASHAMAIL_API_KEY`. Конфигурация необязательна:

```yaml
# config/packages/dashamail.yaml
dashamail:
    # api_key: '%env(DASHAMAIL_API_KEY)%'  # значение по умолчанию
    base_uri: 'https://api.dashamail.com/v2'
    timeout: 30
    connect_timeout: 8
    read_retries: 0
```

Без Symfony можно создать клиент напрямую. Второй аргумент — необязательный `HttpClientInterface` (например, для тестового транспорта):

```php
use DashaMail\SymfonyMailer\DashaMailClient;

$client = new DashaMailClient(getenv('DASHAMAIL_API_KEY'));
$balance = $client->getBalance();
```

### Методы и параметры

Методы сгруппированы по operationId. Путь, HTTP-метод и имя PHP-метода для каждой из 177 операций приведены в [ENDPOINTS.md](ENDPOINTS.md).

Идентификаторы пути передаются отдельными аргументами слева направо, затем идёт массив параметров OpenAPI:

```php
$client->getMember($listId, 'reader@example.org');
$client->checkMessage($transactionId);
$client->addMember($listId, [
    'email' => 'reader@example.org',
    'merge_1' => 'Иван',
    'update' => 1,
]);
```

Параметры со значением `null` опускаются. Флаги присутствия передаются как `1` (или `true`), отсутствие флага поле не отправляет. Для массивов `batch`, `fields`, `headers`, `attachments`, `inline` и других структурированных полей передавайте PHP-массив: клиент сам сформирует JSON-строку, которую ожидает REST API. Это также работает для `list_id` в `create-campaign`, `update-campaign`, `create-automation`, для вариантов A/B в `create-ab`/`update-ab` и для массива адресов в `test-campaign`. Поле `domains` в `site-update` остаётся обычным JSON-массивом.

```php
$result = $client->addMembersBatch($listId, [
    'batch' => [
        ['email' => 'one@example.org'],
        ['email' => 'two@example.org'],
    ],
]);

$accepted = $result->acceptedMembers();     // принятые строки
$counts = $result->rejectionCounts();       // например ['fake_count' => 1]
```

Успешный HTTP-статус не означает, что каждая строка пакета принята: проверяйте и `acceptedMembers()`, и счётчики отказов. Для произвольного нового метода есть `invoke($operationId, $pathIds, $params)`.

### Ответ

`Response` содержит:

- `data` — значение `response.data` для JSON-ответа; для CSV-выгрузки — строка, для бинарного изображения — байты;
- `status` — HTTP-статус;
- `meta` — метаданные пагинации из конверта, если они есть;
- `raw` — исходный JSON-конверт целиком (для CSV и бинарных ответов пуст);
- `contentType` и `headers` — тип и заголовки ответа.

Ответ может содержать персональные данные; не логируйте его целиком. Для операций с HTTP 204 `data` равна `null`. `Response::transactionId()` проверяет наличие идентификатора у ответа отправки.

### Ошибки и повторы

- `ApiException` — ошибка API. Доступны `$status`, `$apiCode`, `getApiMessage()`, `$retryAfter`, `$requiredScope`, `$details` и `isRetryable()`. DashaMail иногда возвращает код ошибки в HTTP 200 — это тоже `ApiException`.
- `ConnectionException` — не удалось установить соединение или получить ответ. Исходная транспортная ошибка лежит в `getPrevious()`.
- `InvalidResponse` — успешный статус с некорректным JSON, отсутствующим `data` или неподтверждённым удалением.

`read_retries` (0–3) добавляет повторы только для GET при сетевой ошибке, `408`, `429` или `5xx`. Учитывается `Retry-After`, но ожидание больше пяти секунд не выполняется — ошибка возвращается сразу. POST, PUT, PATCH, DELETE и отправка писем не повторяются. Редиректы не выполняются. Повтор GET безопасен, но не гарантирует, что предшествовавший POST не был принят.

### Изображения и шаблоны

```php
$image = $client->optimizeFile(
    $pngBytes,
    'logo.png',
    ['response' => 'binary', 'max_width' => 800],
);
file_put_contents('optimized.png', $image->data);
```

При `response=binary` метод возвращает байты изображения в `data` и MIME-тип в `contentType`. `optimizeFile()` отправляет multipart; `optimizeImage(['image' => base64_encode($bytes)])` использует JSON-вариант API. Проверяйте `contentType` перед сохранением.

`sendBatch(array $messages)` последовательно отправляет каждое сообщение отдельным запросом и возвращает массив с исходными ключами: значением будет `Response` или исключение для этого письма. `sendWithTemplate($id, $variables, $message)` загружает HTML шаблона и заменяет `{{name}}` только в текстовых узлах HTML; значения экранируются, а содержимое атрибутов, комментариев, `<script>` и `<style>` не изменяется. Это не контекстно-зависимый шаблонизатор: для переменных в атрибутах, ссылках, JavaScript или CSS отрендерите письмо через Twig и передайте готовый HTML в `message`.

CSV-выгрузки сайтов возвращаются как строка без JSON-конверта:

```php
$csv = $client->siteLeads(42, ['format' => 'csv']);
file_put_contents('leads.csv', $csv->data);
```

Для импорта подписчиков из локального файла используйте документированное multipart-поле `import-file`:

```php
$result = $client->importMembersFile(
    $listId,
    file_get_contents('/path/to/subscribers.csv'),
    'subscribers.csv',
    ['email' => 0, 'type' => 'csv', 'merge_1' => 1],
);
```

## Транзакционные вебхуки

Для приёма событий установите необязательные компоненты:

```sh
composer require symfony/webhook symfony/remote-event
```

Ключ подписи вебхука выдаётся отдельно от API-ключа. Укажите его в маршруте вебхуков и включите сервис парсера:

```dotenv
DASHAMAIL_WEBHOOK_SECRET=YOUR_WEBHOOK_KEY
```

```yaml
# config/packages/framework.yaml
framework:
    webhook:
        routing:
            dashamail:
                service: dashamail.webhook.request_parser
                secret: '%env(DASHAMAIL_WEBHOOK_SECRET)%'
```

Стандартный маршрут WebhookBundle будет доступен по адресу `https://ваш-сайт/webhook/dashamail`. Укажите его в личном кабинете DashaMail для нужных событий. Парсер принимает JSON и `application/x-www-form-urlencoded`, проверяет подпись, удаляет поле `secret` из полезной нагрузки и возвращает `RemoteEvent`:

| Событие DashaMail | Событие Symfony |
| --- | --- |
| `sent` | `MailerDeliveryEvent::RECEIVED` |
| `delivered` | `MailerDeliveryEvent::DELIVERED` |
| `dropped` | `MailerDeliveryEvent::DROPPED` |
| `bounced`, `bounce_category` не `sft` | `MailerDeliveryEvent::BOUNCE` |
| `bounced`, `bounce_category=sft` | `MailerDeliveryEvent::DEFERRED` |
| `opened` | `MailerEngagementEvent::OPEN` |
| `clicked` | `MailerEngagementEvent::CLICK` |
| `complained` | `MailerEngagementEvent::SPAM` |
| `unsubscribed` | `MailerEngagementEvent::UNSUBSCRIBE` |

У известных событий заполнены получатель, дата, тег из `campaign_id`, метаданные из JSON-строки `custom_vars` и причина для событий доставки. Неизвестное, но подписанное событие не отклоняется: оно возвращается как общий `RemoteEvent` с именем `dashamail.<event>`. `getId()` — стабильный SHA-256 от типа, `message_id`, получателя, времени и необязательных URL/кода; он подходит для идемпотентной обработки. Значение `event_time` без часового пояса по умолчанию трактуется как `Europe/Moscow`; другой пояс можно передать в `new DashaMailPayloadConverter('UTC')`.

Коды ответа: `200` — событие принято; `403` — неверная или отсутствующая подпись; `406` — неподходящий запрос или некорректные поля; `500` — не задан ключ вебхука. Подпись DashaMail — `md5(email . message_id . webhook_key)`, поэтому она подтверждает получателя и `message_id`, но не тип события и его время. Используйте HTTPS, храните ключ в секрете, не полагайтесь только на подпись для критических действий и делайте обработчики идемпотентными. Сверяйте статус отправки с REST API, если событие запускает возврат денег или другое необратимое действие.

## Разработка

```sh
composer install
composer check          # контракт, PHPStan и все тесты
composer test:unit
composer test:functional
composer analyse
composer audit:contract
```

Тесты не обращаются к сети и не требуют ключа. Они вызывают все 177 публичных методов через тестовый HttpClient, проверяют путь, метод, авторизацию, конверт ответа, ошибки, повторы, MIME-преобразование, DSN и сборку контейнера Symfony. Матрица CI проверяет PHP 8.1–8.5 и доступные для них версии Symfony.

При обновлении API в репозитории скачайте актуальный OpenAPI и сверьте его:

```sh
curl -fsSL https://dashamail.ru/api/collections/dashamail-api-v2.openapi.json -o /tmp/dashamail-openapi.json
python3 scripts/generate.py --source /tmp/dashamail-openapi.json --check
python3 scripts/audit_contract.py
```

После намеренного обновления контракта перегенерируйте файлы командой без `--check` и просмотрите diff.

```sh
python3 scripts/generate.py --source spec/openapi.json
```

MIT. Copyright (c) 2026 DashaMail.
