# Выпуск 1.0.0

Пакет `dashamail/symfony-mailer` готов к публикации в Packagist после создания тега `v1.0.0` в организации DashaMail. Версия Composer определяется тегом, отдельное поле `version` в `composer.json` не задаётся.

## Перед публикацией

1. Создайте (если его ещё нет) публичный репозиторий `DashaMail/dashamail-symfony-mailer` и убедитесь, что он принадлежит DashaMail. Ссылки `support.issues` и `support.source` в `composer.json` указывают на этот адрес; до создания репозитория они недоступны.
2. Проверьте, что в публикуемых архивах нет ключей, `.env.local`, `vendor`, кешей
   и файла `composer.lock`. Секреты и учётные данные в пакет не входят.
3. Запустите проверки в чистом клоне:

```sh
composer validate --strict
composer update --prefer-dist --no-interaction
composer audit --locked
composer check
```

`composer check` последовательно проверяет снимок контракта, все 177 операций и запускает статический анализ с полным набором автономных тестов. Сеть и API-ключ для этих проверок не нужны.

4. Проверьте установку в отдельном Symfony-приложении:

```sh
composer config repositories.dashamail vcs https://github.com/DashaMail/dashamail-symfony-mailer
composer require dashamail/symfony-mailer:^1.0
```

Для проверки локального архива можно использовать `repositories` типа `path` или `artifact`. После установки убедитесь, что бандл зарегистрирован в `config/bundles.php` и что DSN `dashamail+api://...@default` создаёт транспорт в тестовом окружении.

5. Соберите два разных архива. Полный snapshot исходников нужен для создания
   репозитория и проверки контракта; Composer-дистрибутив — только для установки
   пакета:

```sh
git archive --format=zip --prefix=dashamail-symfony-mailer/ \
  -o ../dashamail-symfony-mailer-1.0.0.zip v1.0.0

composer archive --format=zip --file=../dashamail-symfony-mailer-1.0.0-composer
```

Полный source snapshot `dashamail-symfony-mailer-1.0.0.zip` содержит `src`,
`examples`, документацию, `composer.json`, `.github`, `tests`, `scripts`, `spec`,
`phpunit.xml.dist`, `phpstan.neon.dist`, `.gitignore` и `.gitattributes`.
Composer-дистрибутив `dashamail-symfony-mailer-1.0.0-composer.zip` содержит
`src`, `examples`, документацию и `composer.json`, но не тесты, CI, `scripts`,
`spec` и конфигурации инструментов — они исключены настройкой `archive.exclude`.
Не подменяйте полный snapshot Composer-дистрибутивом.

## Проверка доставки

Автономные тесты проверяют HTTP-контракт, MIME-преобразование, ошибки, повторы, DSN и сборку DI-контейнера, но не отправляют настоящие письма. Перед тегом выполните одну контролируемую отправку в отдельном тестовом аккаунте:

```sh
export DASHAMAIL_API_KEY='...'
export DASHAMAIL_TEST_FROM='sender@your-verified-domain.example'
export DASHAMAIL_TEST_TO='approved-recipient@example.org'
php examples/send.php
```

Отправитель должен быть подтверждён в DashaMail, а получатель — заранее согласован. Проверьте `transaction_id` в выводе, затем статус через `checkMessage()` и журнал. Не используйте производственный аккаунт и массовую рассылку для проверки.

Проверка неверного ключа безопасна и не требует учётной записи:

```sh
DASHAMAIL_API_KEY='invalid-token-for-smoke-test' php examples/balance.php
```

Ожидается `ApiException` с HTTP-статусом 401 или 403 и кодом DashaMail, без отправки писем. В ходе подготовки выпуска такой запрос к `GET /account/balance` вернул HTTP 401 и код 401.

## Матрица совместимости

Локально проверены:

- PHP 8.5.12 с Symfony 8.2.2, PHPUnit 13.5.5, PHPStan 2.4.1 — полный набор тестов.
- PHP 8.5.12 с Symfony 7.4.27 — полный набор тестов.
- PHP 8.5.12 с минимальными зависимостями Symfony 6.4.53 и PHPUnit 10.5.62 — полный набор тестов; предупреждения о устаревании в старых зависимостях не относятся к коду пакета.

Конфигурация CI охватывает PHP 8.1–8.5 на Ubuntu. PHP 8.1 устанавливает Symfony 6.4, PHP 8.2 — Symfony 7, PHP 8.4.1+ — Symfony 8. Если для конкретной версии PHP доступна новая major-версия Symfony, Composer выбирает её в пределах объявленных ограничений.

Опция `connect_timeout` передаётся в `symfony/http-client` только начиная с 8.1 (проверено на 8.2.2). На Symfony 6.4 и 7.4 пакет работает, но действует общий `timeout`.

## Тег и публикация

```sh
git tag -a v1.0.0 -m 'dashamail/symfony-mailer 1.0.0'
git push origin main
git push origin v1.0.0
```

После этого отправьте публичный репозиторий в Packagist от имени DashaMail. Дождитесь обновления метаданных и проверьте установку командой `composer require dashamail/symfony-mailer:^1.0` в пустом проекте. Рецепт Symfony Flex не поставляется: пользователь добавляет `DashaMail\SymfonyMailer\DashaMailBundle` в `config/bundles.php` вручную.

## Обновление контракта

Снимок OpenAPI и SHA-256 зафиксированы в `spec/SOURCE.md`. Для планового обновления:

```sh
curl -fsSL https://dashamail.ru/api/collections/dashamail-api-v2.openapi.json -o spec/openapi.json
python3 scripts/generate.py --source spec/openapi.json
python3 scripts/audit_contract.py
composer check
```

Проверьте diff `src/Api/Operations.php`, `src/Api/Routes.php`, `src/Api/Request.php` и тестов: число операций может измениться, а для новых полей могут понадобиться правила сериализации. После этого выпустите новую версию по SemVer.

## Безопасность

Не передавайте API-ключ и ключ вебхука через URL, логи или клиентский JavaScript. Для вебхуков используйте HTTPS и идемпотентные обработчики: подпись DashaMail покрывает адрес и `message_id`, но не тип события и время. Подробности — в [SECURITY.md](SECURITY.md).
