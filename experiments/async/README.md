# Лаборатория thesis/async · PHP 8.6

[Код](variants/) · [Следующий эксперимент](PLAN.md) · [Сервер и протокол](MEASURE.md) · [Архив](history/) · [Промпт для Codex](CONTINUE.md)

**Главный вопрос** — можно ли оставить задачу живой между HTTP-запросами, освободить её стек и сохранить скорость прогретого сервера? В [последнем исследовании](history/methods/REPORT.md) на 5 000 соединений PHP-память уменьшилась со 124 до 40 МБ. На прогретых 4 000 соединений скорость снизилась примерно на 8%. Второй эффект нужно перепроверить с контролем шума.

## Открыть реализацию

В каждом каталоге [variants/](variants/) лежат полные деревья `src` пакетов async, net, io и http-server. Их можно открыть в IDE и менять. Тесты, остальные пакеты и зависимости общие. Ветки с результатами, собранные вручную копии и прежняя облачная сессия для запуска не нужны.

| Вариант | Назначение | Задача | Ожидание | HTTP |
|---|---|---|---|---|
| [main](variants/main/) | Контроль на 28e917d0 | [Task](variants/main/async/src/Internal/Task.php) | [Suspension](variants/main/async/src/Internal/Suspension.php) | [Connection](variants/main/http-server/src/Server/Internal/Connection.php) |
| [solo](variants/solo/) | Ветка на abd8c4dc. Внешний join владеет стеками | [Task](variants/solo/async/src/Internal/Task.php) | [Suspension](variants/solo/async/src/Internal/Suspension.php) | [Connection](variants/solo/http-server/src/Server/Internal/Connection.php) |
| [detached](variants/detached/) | Освобождение стека через генератор | [Task](variants/detached/async/src/Internal/Task.php) | [Steps](variants/detached/async/src/Internal/Steps.php) | [Connection](variants/detached/http-server/src/Server/Internal/Connection.php) |
| [plain](variants/plain/) | Освобождение стека через возврат из метода | [Task](variants/plain/async/src/Internal/Task.php) | [Suspension](variants/plain/async/src/Internal/Suspension.php) | [Connection](variants/plain/http-server/src/Server/Internal/Connection.php) |

Чтобы проследить простой в plain, начните с [Listener::serveConnection](variants/plain/http-server/src/Server/Internal/Listener.php). После ответа [Connection](variants/plain/http-server/src/Server/Internal/Connection.php) сохраняет [HeadReader](variants/plain/http-server/src/Server/Internal/HeadReader.php). До готовности сокета остаются активными [срок чтения](variants/plain/http-server/src/Server/Internal/SocketDeadlines.php) и [регистрация](variants/plain/async/src/StreamWatcher.php). Когда [Socket](variants/plain/net/src/Socket.php) снова можно читать, задача возвращается в общую очередь. Внутри исполняющегося обработчика стек остаётся живым.

**Папка packages в корне соответствует solo.** Код для измерений берётся из variants. Если IDE показывает несколько определений класса, откройте каталог одного варианта или исключите history, var и соседние варианты из индекса.

## Начать на другой машине

Из существующего клона thesis с чистым или занятым рабочим деревом удобно создать отдельный worktree. Команды для первой установки

```sh
git fetch origin research/async-lab
git worktree add -b research/async-lab ../thesis-async-lab origin/research/async-lab
cd ../thesis-async-lab
docker pull ghcr.io/phpyh/php:8.6
make install
sh lab list
sh lab smoke plain
```

Если ветка уже есть локально, перейдите в её worktree и выполните `git pull --ff-only`. Для установки нужен Docker с Compose и зависимостями разработки из composer.lock. Сами проверки идут в Linux-контейнере с выключенной внешней сетью. На Docker Desktop сначала проверьте доступность каталога worktree для Docker и выделите минимум три CPU для mixed.

## Проверить одну идею

```sh
sh lab new plain adaptive
# Измените PHP-файлы в experiments/async/variants/adaptive/
sh lab test adaptive
sh lab compare plain plain stable 4000 3
sh lab compare plain adaptive stable 4000 3
sh lab compare solo adaptive auto 15000 3
```

`new` создаёт независимую копию и отказывается перезаписывать существующее имя. Каждый запуск копирует исходники во временный контейнер. Изменения сохранённых PHP-файлов видны сразу при следующем запуске. Установка зависимостей между измерениями не нужна.

| Команда | Что проверяет |
|---|---|
| `sh lab smoke plain` | HTTP, остановка, таймауты, отмена и короткий TCP-прогон |
| `sh lab test plain` | Шесть наборов тестов, проверки времени жизни и smoke |
| `sh lab compare fiber solo micro 1000 3` | Создание, пауза, завершение, checkpoint, отмена, I/O и память. Чистый Fiber — нижний ориентир без гарантий группы |
| `sh lab compare solo plain forced 5000 3` | Время работы отдельно от принудительной сборки после каждой фазы |
| `sh lab compare solo plain auto 15000 3` | Холодное открытие, простой, повторные запросы и рост с обычным GC |
| `sh lab compare solo plain stable 4000 3` | 12 проходов по пулу и рост на 1 + 1 000 соединений |
| `sh lab compare solo plain mixed 32 3` | Две группы по 32 клиента, GET и POST, одиночные запросы и конвейер из 16, tracing JIT |

Последнее число задаёт количество блоков по четыре отдельных процесса. При одинаковых именах A и B получаем контроль шума. Положительная дельта означает увеличение метрики. Для задержки это ухудшение.

## Передать результат с ноутбука на сервер и обратно

Каждый запуск создаёт каталог в `var/async-lab/`. В Git отправляйте код кандидата и запись в [плане](PLAN.md). На сервере проверяйте тот же коммит. Для сохранения результата выберите завершённый каталог с `completed.txt`, скопируйте его целиком в `experiments/async/runs/<дата>-<гипотеза>/` и добавьте рядом короткий вывод. Секреты и локальные пути в вывод не включайте. Результаты экспериментов хранятся рядом с кодом. Временные каталоги и vendor остаются локальными.

## История

| Вопрос | Отчёт | Исходники и измерения |
|---|---|---|
| Как GC достигает соседних задач? | [Граф ссылок](history/lab/REPORT.md) | [Код](history/lab/variants/) · [Данные](history/lab/data/) |
| Стоит ли заменять связи числами? | [Числовые ID](history/numbers/REPORT.md) | [Packed](history/numbers/variants/packed/packages/async/src/Internal/Task.php) · [Данные](history/numbers/data/) |
| Какие классы и связи можно убрать? | [Объектная модель](history/objects/REPORT.md) | [Код](history/objects/variants/) · [Данные](history/objects/data/) |
| Кто удерживает приостановленный Fiber? | [Владение](history/stacks/REPORT.md) | [Код](history/stacks/variants/) · [Данные](history/stacks/data/) |
| Можно ли обойти очередь или использовать генераторы? | [Диспетчеризация](history/dispatch/REPORT.md) | [Код](history/dispatch/variants/) · [Данные](history/dispatch/data/) |
| Можно ли вернуть стек между запросами? | [Обычные методы](history/methods/REPORT.md) | [Код](history/methods/variants/) · [Данные](history/methods/data/) |

В архиве 72 варианта, включая инструментированные копии. Каждый исторический каталог содержит полные изменённые PHP-файлы относительно зафиксированной базы. В removed.txt перечислены исключённые файлы. Сборку из копии каталога описывает README соответствующего этапа. Названия локальны для этапа. Например, ранний objects/plain отличается от сегодняшнего plain.
