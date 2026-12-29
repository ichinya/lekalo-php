# lekalo-php

Языковой адаптер [Lekalo](https://github.com/ichinya/lekalo) для PHP: понимание PHP-кода, типов и символов, привязка к исходникам, общие интеграции Mago и Testo.

- Протокол к ядру — существующий lekalo.target process/JSON protocol.
- Framework-пакеты (lekalo-php-laravel, lekalo-php-symfony) подключаются через versioned provider API — issue [#1](https://github.com/ichinya/lekalo-php/issues/1).
- Общий план отделения — [ichinya/lekalo#241](https://github.com/ichinya/lekalo/issues/241).

## Подключение к проекту

В каталоге приложения выполните:

```sh
lekalo init --runtime gh/ichinya/lekalo-php --rules gh/ichinya/lekalo-php-laravel --component-path routes
lekalo runtime lock
lekalo validate --strict
```

Публичный манифест `lekalo.package.json` поставляет `runtime/check.php` по протоколу `lekalo/runtime/v1`. Для запуска нужен PHP CLI 8.x с tokenizer. Версия пакета независима от версии интерпретатора. Для `http.routes/v1` поддерживаются статические вызовы (`php.static-router/v1`), атрибуты методов (`php.attribute-router/v1`) и с версии 0.4.0 вызовы на экземплярах (`php.instance-router/v1`). Пакет с собственным описанием получает свои маршруты. Правила без описания получают объединённый список.

### Маршруты экземпляров

Пример настройки содержит [пакет правил Phalcon 6](https://github.com/ichinya/lekalo-php-phalcon/blob/main/contracts/http.json). В `files` перечисляют пути от корня компонента. Путь с завершающим `/` выбирает PHP-файлы каталога. В `classes` каждому полному имени класса соответствует объект с `methods` и минимальным числом аргументов `min_args` (по умолчанию 1). Путь задаётся первым аргументом. Значение метода в `methods` определяет источник HTTP-метода.

| Значение | Поведение |
| --- | --- |
| `"GET"` и другие глаголы в верхнем регистре | Фиксированный HTTP-метод |
| Положительное целое | Индекс аргумента с литеральной строкой или списком методов, начиная с нуля |
| `null` | Метод задаётся последующим вызовом в цепочке |
| `"ignore"` | Служебный вызов без регистрации маршрута |

В `chain` значение `methods` заменяет список глаголов первым аргументом вызова, а `metadata` сохраняет маршрут. Без явного HTTP-метода факт не создаётся. Рантайм отслеживает прямое присваивание `$r = new Router(...);` и последующие отдельные вызовы на верхнем уровне одного файла. При вычисляемом пути, неизвестном вызове на отслеживаемом объекте или неоднозначном использовании он возвращает `partial`. Код приложения не исполняется.

## Состав PHP-адаптера

| Путь | Содержимое |
| --- | --- |
| `src/provider.php` | Контракт провайдеров `dev.lekalo.provider@0.1.0` (`lekalo/provider/v0.1.0`): закрытый реестр, детерминированные переговоры версий, стабильные коды отказов `provider-missing` / `provider-duplicate` / `provider-version-conflict`. |
| `src/kernel.php`, `src/{ai-lint,analyzer,strict-profile,scenario-map,type-*,operation-*,route-policy,route-map}.php` | Языковое ядро: протокол, декодер, канонический вывод, типы, операции, generic-HTTP route map, статический lint. Ядро не называет ни один фреймворк. |
| `mago-toolchain.lock.json` | Пин тулчейна Mago (языковая custody). |
| `tests/protocol.php` | Сюита протокола: 152 проверки, включая переговоры провайдеров с синтетическим фикстурным провайдером (критерий приёмки lekalo-php#1) и child-лег пустого реестра. |
| `tests/analyzer.php` | Сюита analyzer-шва: 61 проверка. |
| `main.php` | Source-режим без провайдера: `describe`/`scan`/типы/операции работают; framework-семейства отказывают типизированно (`provider-missing`). |
| `lekalo.php-build.json` | Манифест сборки runtime: порядок PHP-модулей, ресурсы и версия provider API. |
| `build.php`, `build-lib.php` | Сборщик самостоятельного артефакта из runtime и выбранных пакетов правил. |
| `tests/composition.php` | Runtime без Laravel, сторонние rules, детерминизм, границы входов и конфликты providers. |

## Независимая сборка runtime и правил

```sh
# PHP без framework-пакета: target=php, identity=lekalo-target-php
php -n build.php --output /tmp/php-adapter.php

# Совместимая Laravel-композиция; путь может указывать на любой checkout
php -n build.php --rules ../lekalo-php-laravel \
  --id lekalo-target-php-laravel --target php-laravel \
  --output /tmp/laravel-adapter.php

# Проверка сохранённых байтов без перезаписи
php -n build.php --output /tmp/php-adapter.php --check
php -n tests/composition.php
php -n tests/services.php
```

`--runtime DIR` выбирает другой runtime-пакет; `--rules DIR` можно повторить
до восьми раз. Имена репозиториев не участвуют в выборе. Каждый каталог
содержит `lekalo.php-build.json` со схемой `lekalo/php-package/v1`, ролью
`runtime` или `rules`, `id`, `version`, `provider_api`, списком `modules`
и объектом `resources` (имя PHP-константы → относительный файл).
Модули — PHP-фрагменты с `<?php` и LF; они используют общие символы процесса
и не должны требовать соседние файлы во время исполнения готового артефакта.

Сборщик читает исходники как данные, закрепляет их SHA-256 в отчёте и
сортирует пакеты правил по ID. Чужой код при сборке не исполняется.
Несовместимый provider API, повторяющиеся ID, ссылки и выход за каталог
отказывают до записи результата. Runtime регистрирует hooks правил через
`lekalo_provider_register`; пересекающиеся одиночные capability families
отказывают с `provider-capability-conflict`. Scenario runners объединяются
отдельным API; одинаковые runner ID и разные defaults отказывают с
`provider-runner-conflict`.

Для старых сборочных пакетов сборщик также принимает имя `lekalo.package.json`. Версия legacy-композиции сохраняется в `lekalo.php-build.json`.

## Запуск

Матрица запускает тесты в официальных Docker-образах PHP 8.0–8.6.
Для запуска матрицы нужны Docker и PHP CLI 8.0+ с `proc_open`.
Если локального образа `php:8.6-cli` нет, используется тег `8.6-rc`.
Переменная `LEKALO_DOCKER` принимает путь к исполняемому файлу или `sudo docker`.
Без неё скрипт выбирает между Docker и запуском через sudo по результату `docker info`.

```sh
php -n tests/protocol.php
php -n tests/analyzer.php
php -n tests/composition.php
php -n tests/services.php
php -n scripts/version-matrix.php
php -n scripts/version-matrix.php tests/runtime.php
```

Без аргументов запускаются protocol, analyzer, composition и services. Пути к другим наборам
задаются относительно корня пакета. Контейнер получает каталог только для чтения.

Совместимость с 8.0: без `readonly`-свойств и `never` (8.1+) в
раннтайме; `array_is_list` (8.1+) подключается guarded-полифиллом в
kernel — на 8.1+ идёт нативная реализация. Сгенерированный код
type-генератора целится в 8.2+ (`final readonly`) независимо от
раннтайма адаптера.

Сюита `lekalo-php-laravel` запускается из его репозитория и резолвит этот пакет через `../lekalo-php/src` (или переменную `LEKALO_PHP_SRC`).

Статус: исходники и сборка принадлежат этому репозиторию. Монорепа вызывает
закреплённый сборщик над vendored-пакетами для совместимого Laravel-артефакта;
список модулей и ресурсов определяется манифестами пакетов.

## Сервисы PHP

В [services](services/) находятся три самостоятельные программы для PHP CLI 8.0+.
Каждая читает один запрос `lekalo/runtime/v1` со стандартного ввода и выводит JSON.
Composer и фоновые процессы для них не нужны.

- `discovery/php` распознаёт проекты по `composer.json`, `composer.lock` и `artisan`. Команды проекта не запускаются.
- `expressions/php` генерирует PHP-код для `lekalo expressions render FILE --target php`.
- `attachments/operations` и `attachments/routes` используют один валидатор. Он сверяет операции и маршруты Laravel с IR, транспортом, реестром ошибок и дайджестами до генерации.

Скопируйте нужные файлы из `services/` в `tools/` проекта. Добавьте соответствующие
записи в `lekalo.yaml`, заменив прежние команды. Пример для всех четырёх ролей

```yaml
schema: lekalo/runtime-config/v1
services:
  discovery/php:
    command:
      - php
      - tools/lekalo-php-discovery.php
  expressions/php:
    command:
      - php
      - tools/lekalo-expressions-php.php
  attachments/routes:
    command:
      - php
      - tools/lekalo-laravel-attachments.php
  attachments/operations:
    command:
      - php
      - tools/lekalo-laravel-attachments.php
```

Выполните `lekalo runtime lock` и `lekalo runtime check`. При смене PHP или
обновлении скриптов повторите эти команды. В lock-файл входят оба файла каждой команды.

`php -n tests/services.php` проверяет протокол и выполнение сгенерированного кода.
Если `LEKALO_SERVICE_REFERENCE` указывает на каталог с предыдущими исполняемыми
файлами без расширения, тест дополнительно сверяет коды выхода и байты stdout.

## Legacy target contracts

The versioned JSON Schemas in [`contracts/`](contracts/) define the PHP types,
operations, and routes families. Each family publishes its authored input,
derived map, and observed evidence. Applications can pin these schemas from
this repository independently of the Laravel compatibility adapter.

Run the schema checks with PHP 8.3+ and Composer 2. The locked packages
under tests/contracts are used only for testing. The checker compiles
all nine schemas and checks the strict keyword and local reference rules
used by these contracts.

~~~bash
composer install --working-dir=tests/contracts --no-plugins --no-scripts
php tests/contracts/check.php
~~~

Run the Mago integration tests from the staged host checkout prepared by
[Host integration](.github/workflows/host.yml). The recorded suite uses
PHP alone. The real suite requires the Mago version in
[mago-toolchain.lock.json](mago-toolchain.lock.json).

~~~bash
php -n scripts/test-mago-integration.php --fake
php -n scripts/test-mago-integration.php --real --require-available
~~~
