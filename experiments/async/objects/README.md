# Объектная модель thesis/async на PHP 8.6

[Отчёт](REPORT.md) и [пример живого дерева](data/plain-tree.txt). Контрольная ревизия `28e917d05b3c52c4a9a6d2668ea495fa30a97687`. В каталоге PHP-стенды, команды, экспериментальные diff, JSONL и CSV. Исходная копия репозитория и зависимости нужны отдельно.

## Воспроизведение

Использовались PHP 8.6.0 ZTS с Io\Poll и epoll, Linux x86_64, Docker ghcr.io/phpyh/php:8.6, лимит 16 384 открытых дескрипторов для процесса, CPU 0, 1, 2. CLI OPcache включён, JIT отключён кроме нагрузочного теста с tracing JIT. Сценарии используют только loopback и socketpair, каждый контейнер без внешней сети. Нужны git, sed, tar, patch, Docker с локальным образом, 4 ГБ диска и несколько ГБ памяти. Для измерения нужен vendor с dev-зависимостями из composer.lock именно этой ревизии. Версии приведены в data/locked-versions.txt. Подготовить такой vendor можно в отдельной копии на этой ревизии через `composer install --prefer-dist --no-plugins --no-scripts`.

Пересчёт CSV из имеющихся данных выполняется через `sh container.sh sh run summarize.php` из распакованного каталога. Для независимого повтора в свежей копии архива сохраните прежние данные отдельно.

```sh
mv data published
sh bootstrap.sh /absolute/path/to/thesis-with-locked-vendor
sh all.sh
```

bootstrap.sh извлекает точный git archive, копирует vendor, пересобирает autoload и делает копии в prepare.sh. Патчи альтернативные, каждый применяется к исходному main. Все 17 копий src воспроизведены и сверены с измеренными файлами. Тесты async и исходники http-server сверены с main. Результат в data/replay.log. Команды измерений перезаписывают одноимённые файлы.

## Быстрые проверки после подготовки

```sh
sh container.sh sh run inspect.php plain 0
sh container.sh sh run inspect.php sparse 0
sh container.sh sh run capture.php plain 5000 timer 32
sh container.sh sh run capture.php main 5000 deferred 32
sh container.sh sh run shape.php small 4096 1
sh container.sh sh run micro.php plain 15000
sh container.sh sh run pooled.php plain 2048
sh container.sh sh run cancel.php plain 256
sh container.sh sh run stress.php plain 500
sh container.sh sh run lifetime.php plain 200
sh container.sh sh run tcp.php plain 15000 http forced
sh container.sh sh run tcp.php viewed 15000 http auto
sh container.sh sh jit tcp.php plain 32 http auto mixed
sh container.sh sh -ec 'THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh plain'
```

## Варианты

| Каталоги и патчи | Содержание |
|---|---|
| main, fiber | Исходный PHP-код и контроль на чистом Fiber с тем же автозагрузчиком |
| inline, body, pool | Перенос полей Children в Task, перенос выполняемого callback на стек, перенос пула в Loop с новым callable на Fiber. Каждый отдельно |
| simple, nested | Три изменения вместе. Прямые поля или вложенный массив |
| local | Только перенос пула с одним общим callable |
| tree, leaf | Кэшированный callable, локальное тело, облегчённый checkpoint и доступ к контексту. У tree сохранён Children, у leaf прямые поля |
| split, clean | Аналогично, но scope может быть null, ожидание делегируется через Suspension. В split сохранён Children, в clean вложенный массив |
| named, sparse, small | Ожидание вне Task делегировано Loop. Типизированный Children, поля Task или именованный массив с общей пустой константой |
| plain | За основу взят named. Упрощена отмена, убрана повторная проверка контекста при старте |
| stock, brief, viewed | main, small, plain с дополнительной пробой gc_status на границе тика. Используются только с tcp.php |

## Данные

screen.sh проверяет первые гипотезы, check.sh и cpu.sh запускают сравнение трёх схем. more.sh измеряет доступность объектов, сеть и контроль Fiber. plain.sh повторяет тесты с основным кандидатом в отдельной серии, её файлы начинаются на final-. shape.sh проверяет разные формы дерева. repeat.sh повторяет тест одного дочернего исполнителя и парные HTTP-запуски. Для коротких задач pooled.php прогревает 64 исполнителя. В micro.php short у чистого Fiber включает создание нового стека. cancel.php проверяет 64 независимых ожидания с прогретыми воркерами, micro.php отменяет большую группу на общем Deferred. В capture.php пять обращений к одному дереву в каждом процессе. inspect.php читает закрытые поля через Reflection только в диагностическом процессе.

В tasks-summary и pooled-summary время операций измеряется в нс на задачу, контрольные GC в мкс. Объём кучи и RSS в байтах. В tcp-summary время в мкс, cpu и app за фазу, rps в ответах/с. open включает соединение и первый ответ, idle длится 100 мс, repeat даёт 512 одиночных запросов одному клиенту, busy даёт 8 192 запроса на 64 соединениях, sweep и again обходят весь пул пакетами по 32, new и grow открывают ещё одно и до 1 000 соединений. В forced GC отключён на время клиентских измерений, после фазы идёт принудительный проход. В auto паузы измеряются по изменению collector_time, одна проба может включить несколько проходов. Совпадение задержки клиента с паузой оценивается по границе тика. В load-summary cpu и app на ответ. В mixed одновременно работают 32 одиночных клиента и 32 с конвейером глубины 16. p99 конвейера измеряется на 16 ответов. Медианы по запускам одной конфигурации, samples показывает число строк.
