# Воспроизведение экспериментов с владением Fiber

[Результаты](REPORT.md) · [снимок дерева и стеков](data/anchor-tree.txt) · [автоматический GC](data/pressure-summary.csv) · [сеть](data/tcp-summary.csv)

Нужна отдельная копия thesis на 28e917d05b3c52c4a9a6d2668ea495fa30a97687 с vendor этой ревизии и dev-зависимостями из composer.lock. Список версий в data/locked-versions.txt. Если требуется, в этой отдельной копии выполните `composer install --prefer-dist --no-plugins --no-scripts`. Использованы Linux x86_64, PHP 8.6.0 ZTS, Io\Poll с epoll, CLI OPcache, Docker с локальным ghcr.io/phpyh/php:8.6, git, tar, sed и patch. Нужны несколько ГБ памяти и места под копии с vendor. Каждый контейнер использует только loopback и socketpair, лимит 16 384 дескриптора на процесс. Для нагрузочного mixed используется tracing JIT, для остальных JIT отключён. В исходной серии пакеты проверялись на CPU 0 параллельно части сетевых тестов на CPU 1 и 2. Для повторения скрипт запускает серии последовательно.

## Команды из отдельной копии каталога

Пересчёт CSV без vendor доступен через `sh container.sh sh run summarize.php`. Для полного повторения в свежем каталоге выполните

```sh
mv data published
sh bootstrap.sh /absolute/path/to/thesis-with-locked-vendor
sh validate.sh
sh container.sh sh all.sh
```

bootstrap.sh использует git archive фиксированной ревизии и делает независимые копии. validate.sh проверяет сборку по частям и из полных diff, сравнивает async/tests. Каждый из этих скриптов предполагает запуск один раз в чистом каталоге. Вариант anchor собирается из plain и дополнительного патча anchor, solo добавляет compact, lanes добавляет одноимённый патч. **Полные** anchor.diff и solo.diff в этом каталоге применяются по отдельности к исходному main через `patch -p1`. При использовании автозагрузчика из другой копии пересоберите его. Патчи в patches/ применяются по схеме в prepare.sh.

После bootstrap.sh отдельные проверки доступны через

```sh
sh container.sh sh run pressure.php anchor 15000
sh container.sh sh run isolation.php anchor 5000 32
sh container.sh sh run ownership.php anchor 200
sh container.sh sh run inspect.php anchor 0
sh container.sh sh run tcp.php solo 15000 http forced
sh container.sh sh run tcp.php compactprobe 15000 http auto
sh container.sh sh jit tcp.php solo 32 http auto mixed
sh container.sh sh -ec 'THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh anchor'
```

## Карта данных

* В CSV source соответствует имени JSONL. samples считает строки. Для isolation на процесс шесть повторов rotate и один burst, для capture пять повторов. initial и first в них измерены один раз за процесс. Медианы по столбцам считаются независимо. Отдельные ранние файлы pilot, isolate-all сохранены для истории. Новые запуски основных серий обходятся без пилотов.
* pressure-summary содержит total, worst, gc и maxGc в мкс, net в мкс на короткую задачу. В JSONL есть отдельные интервалы passes. n задаёт количество фоновых задач, в каждом запуске ещё 512 пакетов по 128 коротких задач.
* isolation-summary и capture-summary содержат контрольные сборки в мкс, roots до GC и число собранных объектов cycles. Автоматический GC во время этих серий отключён. width задаёт количество stdClass на стек.
* В tasks-summary и pooled-summary время операций в нс на задачу, контрольные GC в мкс. micro сравнивает холодный пакет и прогретый цикл. pooled сравнивает пакеты по 64 исполнителя с повторным использованием стеков, n задаёт число пакетов. В cancel 64 независимых ожидания на пакет. Байты кучи через memory_get_usage, RSS через /proc. Память ядра и клиента не входит.
* В tcp-summary все времена в мкс, cpu и app за фазу. Сначала 16 ответов на прогрев и стартовая сборка. open устанавливает соединения с первым ответом, idle длится 100 мс, one даёт один запрос, repeat даёт 512 последовательных запросов первому клиенту, busy даёт 8 192 на 64 соединениях. sweep и again обслуживают весь пул пакетами по 32. new и grow открывают ещё одно и ещё 1 000 соединений. В forced GC отключён на время клиентских фаз и принудительно запускается после каждой. В auto варианты stock, viewed, tracked, compactprobe соответствуют main, plain, anchor, solo с пробой gc_status на границе тика. maxPass_us может включать несколько проходов. overlap оценивает совпадение со временем клиентского запроса. Для echo на чистом Fiber нет HTTP. В load-summary одновременно работают 32 одиночных клиента и 32 с конвейером глубины 16. p99 конвейера измеряется на 16 ответов, cpu и app на ответ.
* run и jit запускают PHP. verify.sh использует неизменённые тесты пакетов. safety.sh, cpu.sh, net.sh, streams.sh, pressure.sh и control.sh запускают описанные проверки и серии. Не запускайте скрипты с добавлением строк поверх опубликованных данных, если нужна независимая статистика.

В review/ лежат точные копии Task, Suspension, Loop и Children из anchor и WatchedStream из solo для чтения без применения патчей.
