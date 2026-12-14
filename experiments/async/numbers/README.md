# Числовые задачи в thesis/async

Сводка и ограничения в [REPORT.md](REPORT.md). В каталоге находятся PHP-стенды, патчи, shell-команды, JSONL и CSV. Исходное дерево, зависимости и Docker-образ потребуются отдельно.

## Воспроизведение

Исходный объект Git `28e917d05b3c52c4a9a6d2668ea495fa30a97687` проекта thesis-php/thesis. В рабочей ветке можно оставаться на другом коммите. Подготовьте dev-зависимости именно этого объекта по composer.lock с помощью `composer install --prefer-dist --no-plugins --no-scripts` в отдельной копии. Скрипт копирует vendor из каталога, переданного первым аргументом. Список версий в data/locked-versions.txt. Использован PHP 8.6.0 ZTS, ghcr.io/phpyh/php:8.6, Linux x86_64 с epoll, pcntl, CPU 0, 1, 2, лимитом 16 384 файлов на процесс. Нужны Docker, tar, git, patch, sed, 3 ГБ свободного диска и несколько ГБ памяти. Образ требуется локально. Контейнер запускается без внешней сети.

Для одного пересчёта CSV из поставленных JSONL достаточно выполнить `sh container.sh sh run summarize.php` в распакованном каталоге. Для нового прогона сохраните поставленные результаты отдельно.

```sh
mv data published
sh bootstrap.sh /absolute/path/to/checkout-with-locked-vendor
sh all.sh
```

Команда bootstrap делает git archive, копирует vendor, строит autoload, затем применяет патчи только в копиях. Патчи numeric, flat, fast, weak, packed и direct альтернативные и включают изменения async целиком. У каждого отдельно применяется transport к http-server. Точная раскладка в prepare.sh. Вариант kernel оставляет HTTP из main. Для проверки патчей я повторил сборку всех 13 вариантов на копиях src и сравнил её с измеренными файлами. Вывод в data/patches.log.

Выборочный запуск после подготовки или в готовом каталоге var/next/numbers можно выполнить по одной команде.

```sh
sh container.sh sh -ec 'THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh fast'
sh container.sh sh run spawn.php fast 500
sh container.sh sh run lifetime.php weak 200
sh container.sh sh run pooled.php numeric 2048
sh container.sh sh run pooled.php fast-spawn 2048
sh container.sh sh run micro.php fast 15000
sh container.sh sh run graph.php fast 5000 deferred
sh container.sh sh run tcp.php fast 15000 http forced
sh container.sh sh run tcp.php sampled 15000 http auto
sh container.sh sh run ramp.php sampled 4000 http auto
sh container.sh sh jit tcp.php fast 32 http auto mixed
```

## Стенды

* check.sh и lifetime.sh запускают неизменённые наборы тестов и дополнительные сценарии. В stress.php проверяются прерывание, освобождение и гонка закрытия. В spawn.php проверяются отмена до старта и во время ожидания, ошибка, освобождение тела, scoped values, deadline, shield, trace, отсутствие аргументов, вложенные задачи, двойное прерывание и очистка. В lifetime.php работает исходная фикстура readable.inc с дополнительным кадром require.
* cpu.sh запускает micro.php, pooled.php и graph.php. Вариант fiber в pooled.php использует прогретые Fiber с очередью. В micro.php short у fiber создаёт новые Fiber. Суффикс -spawn меняет только обычных детей, включая short, но не daemon при отмене или путь I/O. У fast, weak и direct одинаковая реализация задач. В packed дополнительно оптимизированы размер объекта и путь отмены.
* net.sh проверяет HTTP и TCP echo. В auto.jsonl и ramp.jsonl имена stock, sampled, counted, probe соответствуют main, fast, numeric, next с пробой на границе тика. В confirm-auto имена watch и stock обозначают packed и main с той же пробой. В остальных файлах auto без этой пробы доступны суммарные collector_time и runs. В meter.php дополнительно измеряется время обработчика с вычетом GC.
* load.sh тестирует JIT и смешанные запросы. extra.sh запускает дополнительные сравнения, waves.php и пересчёт сводок. Все скрипты работают из корня лаборатории. При повторном запуске они заменяют одноимённые результаты. Запуски измерительных серий внутри каждой команды последовательные.
* В JSONL и CSV время enqueue, park, drain, short, complete, signal, cancel, checkpoint, sum, io и waves.ns задано в нс на операцию. Для GC, latency, CPU, app, wall и outsideGc единица измерения мкс. У TCP cpu и app суммарные за фазу, у load на один ответ. rps — ответы за секунду, heap и rss — байты. В sweep и again запросы идут пакетами по 32, в busy по 64. В mixed задержка pipe измерена для группы из 16 ответов. Медианы считаются по запускам одной конфигурации, p99 отражает выборку внутри каждого запуска.
* Файл data/tasks-summary.csv объединяет micro, extra-micro и io с отдельными строками по источнику. Команды paired.sh, packed.sh и confirm.sh запускают финальные парные серии. Отдельно cancel.php измеряет 64 отмены за раунд. В data/pooled-summary.csv источники отмечены суффиксом -pool или именем pooled. Для быстрой сверки см. source, arm, n, phase и samples. Столбцы с разными единицами не складываются.
