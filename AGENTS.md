# Poster — инструкции агентам

## Контекст

Poster — Laravel + Vue/Inertia: публичный профиль, кабинет, генерация коротких
видео (prompt → image/video/audio → FFmpeg), публикация и уведомления.
Обзор и запуск: [README.md](README.md).

## Правила

- Для Quality First наследуйте настройки проекта, сериала, эпизода и плана. Персонажи,
  жанры, модели и идентификаторы пилотов задаются данными. Проверяйте принадлежность
  материалов сериалу и изоляцию на третьем сериале другого стиля.
- Для каждой новой синтезируемой реплики сохраняйте слышимую подачу в `dialogue[].delivery`.
  Указывайте голос, слова и тайминг отдельно от режиссёрской ремарки. Проверяйте в JSON
  адаптера соответствие ремарки говорящему и конкретной реплике. При готовой фонограмме
  исполнение проверяйте по записи, при синтезе — по звуку полученного дубля.
- В ходе Quality First фиксируйте воспроизводимые дефекты в журнале плана: ожидаемое
  и фактическое поведение, источник расхождения, исправление или открытую задачу,
  проверку и статус выпуска. Производственные материалы и идентификаторы оставляйте
  в локальном baseline.
- Перед изменением рабочего интерфейса изучите Element Book и существующие экраны,
  подготовьте макеты состояний и интерактивный HTML на тестовых данных. Сохраните
  прототип и явное утверждение владельца. После реализации проверьте адаптивность,
  клавиатуру и состояния. Существенные изменения прототипа согласуйте повторно.
- При работе через производственный MCP выполняйте get_shot → resolve → compile →
  preflight → estimate. Для платной отправки требуется одноразовое серверное
  согласование конкретного snapshot и бюджета. На время разработки владелец может
  заранее разрешить ручные запуски для выбранного проекта и сериала. При включённом
  режиме сервер оформляет согласование в пределах заданных лимитов. У материалов
  со статусом прав unknown повторного вопроса владельцу не требуется. Используйте доменные
  инструменты с проверкой принадлежности проекту и сериалу; обход через БД запрещён.
- Применяется стандартный Laravel-профиль: `app/`, `database/`, `routes/`, `tests/`.
  Существующие Actions координируют сценарии, Tasks выполняют отдельные операции.
  Сохраняйте `run()`; не добавляйте слои и интерфейсы без реальной ответственности.
- Перед работой проверьте Git status/diff. Сохраняйте чужие изменения.
  Commit, push, публикация, merge и deploy требуют явного поручения.
- Читайте [docs/general.md](docs/general.md), [docs/architecture.md](docs/architecture.md),
  [docs/code-style.md](docs/code-style.md) и документы затронутой области.
- Для навигации по зависимостям используйте локальный граф Graphify в `graphify-out/`
  (`graph.json`, `graph.html`, `GRAPH_REPORT.md`); создание — `make graph`, обновление —
  `make graph-update`. Команды и ограничения: [docs/project-graph.md](docs/project-graph.md).
  Граф помогает искать код; DI, routes, events/jobs и Eloquent проверяйте по исходникам и тестам.
- Скиллы ai-init находятся в `.agents/skills/et-*/SKILL.md`; источник и commit
  записаны в `docs/ai-init-source.json`. Читайте применимый скилл и его references.
- Проектные навыки фронтенда ищите в `.agents/skills/`.
  Версии перечислены в `sources.json` рядом с каталогами этих навыков.
  Для Vue используйте `vue-best-practices` и профильный навык по задаче. Для UX/UI
  читайте `frontend-design`, `ui-ux-pro-max` и `design-taste-frontend` вместе с правилами Poster.
- Pest: отдельный Feature-файл для каждого HTTP method + named route; Unit-файл
  для одного класса. Без `$this`, Laravel/Pest helpers импортируются через `use function`.
  Общие helpers — только при повторном использовании в нескольких файлах;
  локальные helpers остаются рядом со сценариями. Все запросы используют `route()`.
  Подготовку/fakes, вызов и проверки разделяйте пустыми строками; цепочки из
  нескольких методов записывайте с новым методом на отдельной строке.
- Pest: короткие русские `test()`, функциональные проверки через реальные routes,
  factories/relations, внешние API через fakes. Не подменяйте внутренние слои,
  когда проверяете полный сценарий. Проверяйте payload, persistence и эффекты.
- PHP: native types, точные generics/array shapes, early return, collection-first
  для преобразований, без ведущего `_` у callback parameters. Сохраняйте контракты.
- HTTP-сценарий: Controller → Action → Task → Repository. Контроллер не вызывает Task напрямую,
  не валидирует inline и не меняет модели/сессии. Laravel Data DTO валидирует ввод
  и передаётся в Action; Action координирует сценарий, Task выполняет атомарную операцию.
  Запросы, блокировки, загрузка связей и запись моделей находятся в конкретных
  `app/Repositories`; файловые операции и Media Library lifecycle остаются в Tasks.
  Репозитории возвращают модели, коллекции или DTO, без Builder наружу.
  Составные сценарии делятся на локальные SubActions; Tasks не вызывают друг друга.
- Стабильные внутренние результаты передавайте DTO. Массивы сохраняются на границах
  Eloquent, HTTP/SDK и исторических JSON snapshots; их формат не меняйте при рефакторинге.
- Повторяющиеся наборы значений оформляйте enum; все PHP enum обязаны использовать
  `App\Traits\EnumTrait`. В DTO используйте enum-типы, на границах — backed values.
- Валидация DTO преимущественно в атрибутах Laravel Data; `rules()` — только для
  ограничений, которые нельзя выразить штатными атрибутами без custom Rule.
- Контроллеры содержат один `__invoke`; общие URI-сегменты выносите в `Route::prefix()`.
  Текущий пользователь — `#[CurrentUser]`, выбор guard — `#[Auth]`, конфигурация —
  `#[Config]`; зависимости передавайте через DI там, где метод вызывает контейнер.
- Внутри групп `use` нет пустых строк; между imports классов и функций — пустая строка. После `declare`,
  `namespace` и всего блока imports оставляйте пустую строку.
- Имена классов импортируйте через `use`, включая PHPDoc; не пишите полные namespace в коде.
- Не подавляйте PHPStan blanket ignores/baseline для достижения максимального уровня.
- В тестах запрещены реальные платные API, публикация и уведомления. Не используйте
  рабочую БД; тестовая конфигурация из `phpunit.xml` изолирована.
- Docker Compose проекта изолирован от B2B. Не останавливайте чужие контейнеры,
  не удаляйте volumes. Не переносите секреты и инфраструктурные адреса B2B.
- Проверки и ограничения сообщайте по факту: локальные тесты не доказывают CI/deploy.

===

<laravel-boost-guidelines>
=== .ai/project rules ===

# Poster — инструкции агентам

## Контекст

Poster — Laravel + Vue/Inertia: публичный профиль, кабинет, генерация коротких
видео (prompt → image/video/audio → FFmpeg), публикация и уведомления.
Обзор и запуск: [README.md](README.md).

## Правила

- Для Quality First наследуйте настройки проекта, сериала, эпизода и плана. Персонажи,
  жанры, модели и идентификаторы пилотов задаются данными. Проверяйте принадлежность
  материалов сериалу и изоляцию на третьем сериале другого стиля.
- Для каждой новой синтезируемой реплики сохраняйте слышимую подачу в `dialogue[].delivery`.
  Указывайте голос, слова и тайминг отдельно от режиссёрской ремарки. Проверяйте в JSON
  адаптера соответствие ремарки говорящему и конкретной реплике. При готовой фонограмме
  исполнение проверяйте по записи, при синтезе — по звуку полученного дубля.
- В ходе Quality First фиксируйте воспроизводимые дефекты в журнале плана: ожидаемое
  и фактическое поведение, источник расхождения, исправление или открытую задачу,
  проверку и статус выпуска. Производственные материалы и идентификаторы оставляйте
  в локальном baseline.
- Перед изменением рабочего интерфейса изучите Element Book и существующие экраны,
  подготовьте макеты состояний и интерактивный HTML на тестовых данных. Сохраните
  прототип и явное утверждение владельца. После реализации проверьте адаптивность,
  клавиатуру и состояния. Существенные изменения прототипа согласуйте повторно.
- При работе через производственный MCP выполняйте get_shot → resolve → compile →
  preflight → estimate. Для платной отправки требуется одноразовое серверное
  согласование конкретного snapshot и бюджета. На время разработки владелец может
  заранее разрешить ручные запуски для выбранного проекта и сериала. При включённом
  режиме сервер оформляет согласование в пределах заданных лимитов. У материалов
  со статусом прав unknown повторного вопроса владельцу не требуется. Используйте доменные
  инструменты с проверкой принадлежности проекту и сериалу; обход через БД запрещён.
- Применяется стандартный Laravel-профиль: `app/`, `database/`, `routes/`, `tests/`.
  Существующие Actions координируют сценарии, Tasks выполняют отдельные операции.
  Сохраняйте `run()`; не добавляйте слои и интерфейсы без реальной ответственности.
- Перед работой проверьте Git status/diff. Сохраняйте чужие изменения.
  Commit, push, публикация, merge и deploy требуют явного поручения.
- Читайте [docs/general.md](docs/general.md), [docs/architecture.md](docs/architecture.md),
  [docs/code-style.md](docs/code-style.md) и документы затронутой области.
- Для навигации по зависимостям используйте локальный граф Graphify в `graphify-out/`
  (`graph.json`, `graph.html`, `GRAPH_REPORT.md`); создание — `make graph`, обновление —
  `make graph-update`. Команды и ограничения: [docs/project-graph.md](docs/project-graph.md).
  Граф помогает искать код; DI, routes, events/jobs и Eloquent проверяйте по исходникам и тестам.
- Скиллы ai-init находятся в `.agents/skills/et-*/SKILL.md`; источник и commit
  записаны в `docs/ai-init-source.json`. Читайте применимый скилл и его references.
- Проектные навыки фронтенда ищите в `.agents/skills/`.
  Версии перечислены в `sources.json` рядом с каталогами этих навыков.
  Для Vue используйте `vue-best-practices` и профильный навык по задаче. Для UX/UI
  читайте `frontend-design`, `ui-ux-pro-max` и `design-taste-frontend` вместе с правилами Poster.
- Pest: отдельный Feature-файл для каждого HTTP method + named route; Unit-файл
  для одного класса. Без `$this`, Laravel/Pest helpers импортируются через `use function`.
  Общие helpers — только при повторном использовании в нескольких файлах;
  локальные helpers остаются рядом со сценариями. Все запросы используют `route()`.
  Подготовку/fakes, вызов и проверки разделяйте пустыми строками; цепочки из
  нескольких методов записывайте с новым методом на отдельной строке.
- Pest: короткие русские `test()`, функциональные проверки через реальные routes,
  factories/relations, внешние API через fakes. Не подменяйте внутренние слои,
  когда проверяете полный сценарий. Проверяйте payload, persistence и эффекты.
- PHP: native types, точные generics/array shapes, early return, collection-first
  для преобразований, без ведущего `_` у callback parameters. Сохраняйте контракты.
- HTTP-сценарий: Controller → Action → Task → Repository. Контроллер не вызывает Task напрямую,
  не валидирует inline и не меняет модели/сессии. Laravel Data DTO валидирует ввод
  и передаётся в Action; Action координирует сценарий, Task выполняет атомарную операцию.
  Запросы, блокировки, загрузка связей и запись моделей находятся в конкретных
  `app/Repositories`; файловые операции и Media Library lifecycle остаются в Tasks.
  Репозитории возвращают модели, коллекции или DTO, без Builder наружу.
  Составные сценарии делятся на локальные SubActions; Tasks не вызывают друг друга.
- Стабильные внутренние результаты передавайте DTO. Массивы сохраняются на границах
  Eloquent, HTTP/SDK и исторических JSON snapshots; их формат не меняйте при рефакторинге.
- Повторяющиеся наборы значений оформляйте enum; все PHP enum обязаны использовать
  `App\Traits\EnumTrait`. В DTO используйте enum-типы, на границах — backed values.
- Валидация DTO преимущественно в атрибутах Laravel Data; `rules()` — только для
  ограничений, которые нельзя выразить штатными атрибутами без custom Rule.
- Контроллеры содержат один `__invoke`; общие URI-сегменты выносите в `Route::prefix()`.
  Текущий пользователь — `#[CurrentUser]`, выбор guard — `#[Auth]`, конфигурация —
  `#[Config]`; зависимости передавайте через DI там, где метод вызывает контейнер.
- Внутри групп `use` нет пустых строк; между imports классов и функций — пустая строка. После `declare`,
  `namespace` и всего блока imports оставляйте пустую строку.
- Имена классов импортируйте через `use`, включая PHPDoc; не пишите полные namespace в коде.
- Не подавляйте PHPStan blanket ignores/baseline для достижения максимального уровня.
- В тестах запрещены реальные платные API, публикация и уведомления. Не используйте
  рабочую БД; тестовая конфигурация из `phpunit.xml` изолирована.
- Docker Compose проекта изолирован от B2B. Не останавливайте чужие контейнеры,
  не удаляйте volumes. Не переносите секреты и инфраструктурные адреса B2B.
- Проверки и ограничения сообщайте по факту: локальные тесты не доказывают CI/deploy.

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

=== pbmedia/laravel-ffmpeg/core rules ===

# Laravel FFMpeg

- `pbmedia/laravel-ffmpeg` v9 runs FFmpeg 9.0 or later through Laravel's Process, Storage, Http, and Queue features. Its API is new in v9, so code from v8 tutorials, issues, and forum answers does not run.
- Activate the `developing-laravel-ffmpeg` skill before writing or changing code that uses `ProtoneMedia\LaravelFFMpeg`, such as encoding, probing, frames, watermarks, audio mixing, HLS or DASH streaming, protected playback, or queued exports. To upgrade v8 code, read its `references/upgrading.md` file, which maps every v8 call.
- Upgrade with `composer require pbmedia/laravel-ffmpeg:^9.0`, which needs PHP ^8.4 and `laravel/framework` ^13.44.1. Composer removes `php-ffmpeg/php-ffmpeg`, so delete every `FFMpeg\...` import. Watermark image edits need `intervention/image:^4.2` instead of `spatie/image`. Republish the config with `php artisan vendor:publish --provider="ProtoneMedia\LaravelFFMpeg\Support\ServiceProvider" --tag=config --force`, and check the binaries with `php artisan ffmpeg:doctor`.
- Replace each v8 call with its v9 equivalent:
    - `FFMpeg::fromDisk('uploads')` becomes `FFMpeg::disk('uploads')`.
    - `->inFormat(new X264)` encoded two passes at 1000 kb/s video and 128 kb/s audio, so it becomes `->video('libx264', bitrate: '1000k')->audio('aac', bitrate: '128k')->twoPass()`. A plain `->video('libx264')->audio('aac')` encodes one pass at constant quality.
    - `->addFilter(...)` becomes a builder method such as `->resize(width: 1280)`, `->contain(1280, 720)`, `->cover(1280, 720)`, `->clip(12.5, duration: 8)`, or `->videoFilter('hqdn3d')`.
    - `->addWatermark(fn ($factory) => ...)` becomes `->watermark($logo, fn (Watermark $watermark) => $watermark->right(20)->bottom(20))`, where `$logo` is an opened `Media`.
    - `->exportForHLS()->addFormat(...)` becomes `->hls()->variant('720p', fn (HlsVariant $variant) => ...)`.
    - `->getFrameFromSeconds(10)->export()->save('poster.jpg')` becomes `->frame(at: 10)->save('poster.jpg')`.
    - `->getDurationInSeconds()` becomes `->probe()->duration()`, which returns a `?float`, so `(int) round($duration)` gives v8's whole seconds.
    - `->concatWithoutTranscoding()` and `->concatWithTranscoding()` become `$first->concat($second)` and `$first->concatTranscoded($second)`.
    - `FFMpeg::dynamicHLSPlaylist()` becomes `FFMpeg::disk('streams')->playlist($path)`, or the `Hls` facade's signed playback routes.
    - `->onProgress(fn ($percentage, $remaining, $rate) => ...)` becomes `->onProgress(fn (Progress $progress) => ...)` with the `percentage`, `remainingSeconds`, and `speed` properties, where `speed` is a multiple of real time. Each is a `?float`, such as a percentage of `27.09333`, and with `twoPass()` the percentage runs from 0 to 100 and `remainingSeconds` restarts once per pass.
    - `EncodingException` becomes `MediaException`, and `FFMpeg::cleanupTemporaryFiles()` has no replacement because every operation removes its own workspace.

=== spatie/laravel-medialibrary/core rules ===

## Media Library

- `spatie/laravel-medialibrary` associates files with Eloquent models, with support for collections, conversions, and responsive images.
- Always activate the `medialibrary-development` skill when working with media uploads, conversions, collections, responsive images, or any code that uses the `HasMedia` interface or `InteractsWithMedia` trait.

</laravel-boost-guidelines>
