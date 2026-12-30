# zammad_vk_bot

Двусторонний мост между сообщениями сообщества VK и Zammad:

- входящие сообщения VK создают тикет Zammad от пользователя `{vk_user_id}@vk.local` (при создании тикета в Zammad также передаются последние сообщения диалога) и добавляются в него статьями; поддерживаются вложения, стикеры, голосовые, пересланные и ответные сообщения;
- публичные ответы агентов Zammad (статьи `sender=Agent`, `internal=false`) отправляются пользователю в VK вместе с вложениями.

Стек: PHP 8.3 (php-fpm + nginx), MySQL 8, Guzzle 7. Всё запускается в Docker Compose.

## Состав

| Сервис | Назначение |
| --- | --- |
| `nginx`, `fpm` | принимают вебхуки `/webhook/vk` (VK Callback API) и `/webhook/zammad` (Zammad) |
| `mysql` | очередь событий и сообщений (`vk_event`, `vk_message`, `zammad_message`, `customers`) |
| `in_worker` | VK → Zammad: разбирает `vk_event` и создаёт статьи в Zammad |
| `out_worker` | Zammad → VK: отправляет новые статьи агентов в VK |

## Требования

- Docker и Docker Compose v2;
- публичный HTTPS-адрес для Callback API VK (VK принимает вебхуки только по HTTPS на порту 443).

## Разворачивание

1. Подготовьте конфигурацию:

   ```bash
   cp .env.example .env
   ```

   Заполните `.env` (файл не попадает в git):

   | Переменные | Назначение |
   | --- | --- |
   | `MYSQL_ROOT_PASSWORD`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | доступ к MySQL; для контейнеров `DB_HOST=mysql` |
   | `VK_GROUP_ID` | ID сообщества VK |
   | `VK_ACCESS_TOKEN` | токен сообщества VK с доступом к сообщениям (а также к фото/документам для вложений) |
   | `VK_CALLBACK_SECRET` | секрет из настроек Callback API VK |
   | `VK_CONFIRMATION_CODE` | строка подтверждения из настроек Callback API VK |
   | `VK_API_VERSION` | версия API VK, по умолчанию `5.199` |
   | `ZAMMAD_URL` | адрес Zammad, например `https://zammad.mydomin.com` |
   | `ZAMMAD_API_TOKEN` | API-токен агента Zammad |
   | `ZAMMAD_GROUP` | группа Zammad, в которой создаются тикеты (например, `social`) |
   | `ZAMMAD_OPENED_STATE` | имя статуса Zammad, который ставится тикету при создании и новых сообщениях из VK (по умолчанию `vk_opened`) |
   | `ZAMMAD_CLOSED_STATE` | имя статуса Zammad, который ставится тикету после успешной отправки ответа в VK (по умолчанию `vk_closed`) |
   | `ZAMMAD_WEBHOOK_SECRET` | Signature Token вебхука Zammad |
   | `BOT_ZAMMAD_TOKEN` | Bearer Token вебхука Zammad |

2. Выполните первичную настройку (собирает образ, ставит зависимости Composer, запускает MySQL и применяет `sql/schema.sql`):

   ```bash
   ./setup.sh
   ```

3. Поднимите все сервисы:

   ```bash
   docker compose up -d
   docker compose ps
   ```

   `nginx` публикуется на хосте на порту `8181`; из Docker-сетей он доступен как `http://vk-bot-nginx:80`.

4. Настройте внешний HTTPS-доступ: reverse proxy или туннель должен проксировать публичный домен на `vk-bot-nginx:80` (или `127.0.0.1:8181`). Для VK вебхук должен быть доступен по `https://<домен>/webhook/vk`.

## Настройка Zammad

1. Создайте группу для тикетов из VK (её имя укажите в `ZAMMAD_GROUP`) и пользователя-агента бота с доступом к этой группе.
2. Создайте для этого агента API-токен с правом `ticket.agent` (Настройки → Система → Токены API) и укажите его в `ZAMMAD_API_TOKEN`.
3. Создайте кастомные статусы тикетов (Настройки → Система → Статусы тикетов) с именами из `ZAMMAD_OPENED_STATE` и `ZAMMAD_CLOSED_STATE` (по умолчанию `vk_opened` и `vk_closed`). Бот ставит `ZAMMAD_OPENED_STATE` при создании тикета и новых сообщениях из VK, `ZAMMAD_CLOSED_STATE` — после успешной отправки ответа агента в VK. Ошибки смены статуса только пишутся в лог.
4. Создайте вебхук (Администрирование → Вебхуки):
   - Endpoint: адрес бота, например `https://vk-bot.mydomain.com/webhook/zammad`;
   - Signature Token: значение `ZAMMAD_WEBHOOK_SECRET`;
   - Bearer Token: значение `BOT_ZAMMAD_TOKEN`;
   - метод `POST`, SSL-проверку можно отключить для внутреннего HTTP-адреса.
5. Создайте триггер (Администрирование → Триггеры), который вызывает этот вебхук:
   - событие: создание статьи (`article.action = create`);
   - условия: `article.type_id = Note`, `article.sender_id = Agent`, `article.internal = false`, `ticket.group_id` — группа бота;
   - действие: `Webhook` → созданный вебхук.

   Бот дополнительно проверяет подпись `X-Hub-Signature` и заголовок `Authorization: Bearer ...`, а статьи не от агента или внутренние заметки игнорирует.

## Настройка VK

1. В сообществе VK включите сообщения сообщества и создайте токен доступа сообщества (Управление → Настройки → Работа с API → Ключи доступа) с правами на сообщения, фото и документы. Заполните `VK_GROUP_ID` и `VK_ACCESS_TOKEN`.
2. В разделе «Callback API» укажите:
   - URL: `https://<публичный домен>/webhook/vk`;
   - строку подтверждения — значение `VK_CONFIRMATION_CODE`;
   - секрет — значение `VK_CALLBACK_SECRET`.
3. Подтвердите адрес (VK отправит запрос `confirmation`, бот вернёт строку подтверждения) и включите событие «Новое сообщение» (`message_new`).

## Проверка работы

- Напишите сообщение в сообщество VK — в Zammad должен появиться тикет от пользователя `{id}@vk.local` со статьёй из сообщения.
- Ответьте агентом в тикете Zammad (публичная статья, не внутренняя заметка) — ответ придёт пользователю в VK.
- Логи пишутся в `logs/`:

  ```bash
  tail -f logs/vk_webhook.log logs/zammad_webhook.log logs/in_worker.log logs/out_worker.log
  ```

  Ошибки вебхуков и воркеров — в файлах `*_error.log` и `*.log` в той же директории.

Остановка: `docker compose down` (данные MySQL сохраняются в volume `mysql_data`; для удаления данных используйте `docker compose down -v`).
