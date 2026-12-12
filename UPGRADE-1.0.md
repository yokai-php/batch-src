# UPGRADE FROM 0.8 to 1.0

If you are upgrading from 0.7, follow the [0.7 to 0.8 upgrade guide](UPGRADE-0.8.md) first.

## Requirements

All `yokai/batch*` packages must be upgraded together: they now require each other with `^1.0.0`.

PHP, Symfony and Doctrine requirements are the same as in 0.8.

`yokai/batch` now requires `psr/clock` (interfaces only), see [dates come from a PSR-20 clock](#dates-come-from-a-psr-20-clock-breaking).

## Code changes

### New field: `JobExecution::$launchedAt`

`JobExecution` now tracks when a job was launched (i.e. when `JobLauncherInterface::launch()` was
called), separately from when it started executing.

Two new methods are available:

```php
$execution->getLaunchedAt(): ?DateTimeInterface   // null if not launched yet
$execution->setLaunchedAt(?DateTimeInterface)     // immutable once set, throws ImmutablePropertyException
```

If you create executions through `JobExecutionFactory::create()` (the recommended way), `launchedAt`
is set automatically. No action required.

#### Data migration — `DoctrineDBALJobExecutionStorage`

A new nullable column `launched_at` (datetime) must be added to the job execution table (default:
`yokai_batch_job_execution`).

**Option A — use the built-in `setup()` method**

Call `SetupableJobExecutionStorageInterface::setup()` on the storage service. It is idempotent and
will add the missing column and index without touching existing data.

```php
/** @var \Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage $storage */
$storage->setup();
```

Via the Symfony console command (if `batch-symfony-console` is installed):

```bash
bin/console yokai:batch:setup-storage
```

**Option B — manual migration**

```sql
ALTER TABLE yokai_batch_job_execution
    ADD COLUMN launched_at DATETIME DEFAULT NULL;

CREATE INDEX IDX_yokai_batch_job_execution_launched_at
    ON yokai_batch_job_execution (launched_at);
```

Adapt the column type (`DATETIME`, `TIMESTAMP`, etc.) and the index name to your database platform
and naming conventions.

**Backfill existing rows**

After the column is added, existing rows have `launched_at = NULL`. Backfill them using
`start_time` as a reasonable approximation of when the job was launched:

```sql
UPDATE yokai_batch_job_execution
SET launched_at = start_time
WHERE launched_at IS NULL
  AND start_time IS NOT NULL;
```

#### Data migration — `FilesystemJobExecutionStorage`

Existing JSON files on disk load without error (the deserializer treats a missing `launchedAt` key
as `null`), but the field will remain `null` for all historical executions unless you backfill it.

Use `jq` to add `launchedAt` from `startTime` to every existing file in your batch directory
(default: `var/batch`):

```bash
find var/batch -name '*.json' | while read -r file; do
    jq 'if .launchedAt == null then .launchedAt = .startTime else . end' "$file" > "$file.tmp" \
        && mv "$file.tmp" "$file"
done
```

Adjust the path (`var/batch`) to match your configured storage directory.

---

### Logger architecture refactoring (BREAKING)

The monolithic `JobExecutionLogger` class and `BatchLogger` class have been removed and replaced by
a small, pluggable interface hierarchy.

#### Removed classes

| 0.x class | Replacement |
|-----------|-------------|
| `Yokai\Batch\JobExecutionLogger` | `Yokai\Batch\Logger\InMemoryJobExecutionLogger` |
| `Yokai\Batch\Logger\BatchLogger` | `Yokai\Batch\Logger\YokaiBatchLogger` |
| `Yokai\Batch\JobExecutionLogs` | No direct equivalent — logs are now managed by `JobExecutionLoggerInterface` |

#### New interfaces and classes

| Class / Interface | Description |
|-------------------|-------------|
| `Yokai\Batch\Logger\JobExecutionLoggerInterface` | PSR-3 logger + `getReference()`, `getLogs()`, `getLogsContent()` |
| `Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface` | Creates and restores loggers (`create(string $id)` / `restore(string $ref)`) |
| `Yokai\Batch\Logger\InMemoryJobExecutionLogger` | Default implementation — accumulates logs in-memory |
| `Yokai\Batch\Logger\NullJobExecutionLogger` | Discards all logs — useful in tests |
| `Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory` | Factory for the in-memory logger (registered by default by the Symfony bundle) |
| `Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory` | Factory for the null logger |
| `Yokai\Batch\Logger\YokaiBatchLogger` | Replaces `BatchLogger` — PSR-3 event listener that forwards logs to the active execution logger |

#### `JobExecution::getLogger()` return type changed

```diff
-public function getLogger(): LoggerInterface
+public function getLogger(): JobExecutionLoggerInterface  // extends LoggerInterface
```

This is backwards-compatible for code that only calls PSR-3 methods on the returned logger.

#### Constructor changes — `JobExecutionFactory`

`JobExecutionFactory` now requires a third argument (and a fourth one, the clock):

```diff
new JobExecutionFactory(
    $idGenerator,
    $parametersBuilder,
+    new InMemoryJobExecutionLoggerFactory($clock), // any implementation of JobExecutionLoggerFactoryInterface
+    $clock, // see "Dates come from a PSR-20 clock" below
);
```

In a Symfony application the bundle wires this automatically.

#### Constructor changes — `DoctrineDBALJobExecutionStorage`

`DoctrineDBALJobExecutionStorage` now requires a `JobExecutionLoggerFactoryInterface` as its
second argument (before the options array):

```diff
new DoctrineDBALJobExecutionStorage(
    $doctrine,
+    new InMemoryJobExecutionLoggerFactory($clock), // any implementation of JobExecutionLoggerFactoryInterface
    $options,
);
```

In a Symfony application the bundle wires this automatically.

#### Constructor changes — `JsonJobExecutionSerializer`

`JsonJobExecutionSerializer` now requires a `JobExecutionLoggerFactoryInterface`:

```diff
new JsonJobExecutionSerializer(
+    new InMemoryJobExecutionLoggerFactory($clock), // any implementation of JobExecutionLoggerFactoryInterface
);
```

In a Symfony application the bundle wires this automatically.

#### Replacing `BatchLogger` with `YokaiBatchLogger`

`BatchLogger` and `YokaiBatchLogger` are functionally identical — both are PSR-3 loggers that
forward to the current job execution logger during job execution. Replace any references to
`BatchLogger` with `YokaiBatchLogger`.

---

### Dates come from a PSR-20 clock (BREAKING)

Every date set by the library (launch date, start time, end time, date of the in-memory log lines,
current time of the `TimeScheduler` and of the `{date}` variable) now comes from a
[PSR-20](https://www.php-fig.org/psr/psr-20/) `Psr\Clock\ClockInterface`, instead of `new DateTime()`.
Tests can control these dates, and the library no longer reads the time of the system behind your back.

The core provides two implementations:

| Class | Description |
|-------|-------------|
| `Yokai\Batch\Clock\SystemClock` | Current time of the system, in the default timezone of PHP |
| `Yokai\Batch\Test\Clock\FrozenClock` | For tests: returns the date it was given, until `set()` or `advance()` is called |

Any other PSR-20 implementation works (`symfony/clock` for instance).

**The clock is a required argument**: a forgotten clock is reported by static analysis,
instead of silently falling back to the system clock.

#### Constructor and method changes

```diff
 new JobExecutionFactory(
     $idGenerator,
     $parametersBuilder,
     $loggerFactory,
+    $clock,
 );

 new JobExecutor(
     $jobRegistry,
     $jobExecutionStorage,
     $eventDispatcher,
+    $clock,
 );

 JobWithChildJobs::withAnonymousChildren(
     $children,
     $executionStorage,
+    $clock,
     $eventDispatcher, // still optional, now the 4th argument
 );

-new InMemoryJobExecutionLogger($logs);
+new InMemoryJobExecutionLogger($clock, $logs);

-new InMemoryJobExecutionLoggerFactory();
+new InMemoryJobExecutionLoggerFactory($clock);

-new TimeScheduler($config);
+new TimeScheduler($config, $clock);

-new ReplaceWithVariablesParameterAccessor($accessor, $variables);
+new ReplaceWithVariablesParameterAccessor($accessor, $clock, $variables);

-new BufferingJobLauncher($idGenerator);
+new BufferingJobLauncher($idGenerator, $clock);

 // yokai/batch-monolog
-new StreamJobExecutionLoggerFactory($directory, $processors, $formatter, $subDirectories, $charsPerDirectory);
+new StreamJobExecutionLoggerFactory($directory, $clock, $processors, $formatter, $subDirectories, $charsPerDirectory);

-new StreamJobExecutionLogger($absolutePath, $reference, $processors, $formatter);
+new StreamJobExecutionLogger($absolutePath, $reference, $clock, $processors, $formatter);
```

With named arguments, only the new `clock:` argument has to be added.

#### `JobExecution::createRoot()` requires a logger

`JobExecution` no longer creates an `InMemoryJobExecutionLogger` when no logger is given, because that logger needs a clock.
The logger is now required, and is the third argument:

```diff
-JobExecution::createRoot($id, $jobName, $status, $parameters, $summary, $logger);
+JobExecution::createRoot($id, $jobName, $logger, $status, $parameters, $summary);
```

`JobExecutionFactory::create()` keeps creating the logger with the logger factory: no change if you use it.
In tests, `new NullJobExecutionLogger()` is enough when the logs do not matter.

#### `JobExecution::getDuration()` returns `null` until the job execution has ended

It no longer reads the current time for a job execution that has not started or not ended.

```diff
-public function getDuration(): DateInterval
+public function getDuration(): ?DateInterval
```

For the duration of a running job execution, ask the clock: `$execution->getStartTime()?->diff($clock->now())`.

#### Timezone of the dates

As before, the dates set by the library are in the default timezone of PHP, whatever the timezone of the clock:
the instant comes from the clock, the timezone from `date_default_timezone_get()`.
Storages that write dates without their timezone (Doctrine DBAL) keep reading them back correctly.

The `InMemoryJobExecutionLogger` reads the default timezone of PHP when a line is written
(it used to keep the first default timezone it read, for the whole process).

#### Symfony bundle

The bundle wires the clock automatically: it uses the clock of the application when there is one
(the `clock` service, or else the `Psr\Clock\ClockInterface` service), and a `SystemClock` otherwise.
The chosen clock is the `yokai_batch.clock` service, for the components you build yourself
(a `TimeScheduler` in a job, for instance). Define this service (or alias) yourself to give the bundle a clock of its own.
No configuration change is required.

---

### New bridge: `yokai/batch-monolog`

A new optional bridge package adds file-based log storage for job executions via
[Monolog](https://seldaek.github.io/monolog)'s `StreamHandler`.

```bash
composer require yokai/batch-monolog
```

It requires `monolog/monolog` 3.12 or later, the first version that reads the date of log records from a PSR-20 clock.

Each job execution gets its own log file named after its id:

```php
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;

new StreamJobExecutionLoggerFactory(
    directory: '/var/log/batch',
    clock: $clock, // any implementation of Psr\Clock\ClockInterface
);
```

For large workloads, files can be spread across nested subdirectories, named after a hash of the job execution id:

```php
new StreamJobExecutionLoggerFactory(
    directory: '/var/log/batch',
    clock: $clock,
    subDirectories: 2,
    charsPerDirectory: 2,
    // a job "60996f72" is stored at /var/log/batch/38/06/60996f72.log
);
```

Monolog processors and a custom formatter can also be injected to control how records are written.

In a Symfony application, configure the bridge through the bundle (see below).

---

### Symfony bundle configuration — job execution log storage

A new `logging` key controls how job execution logs are stored.
The default behaviour is unchanged (`memory` — logs kept in memory, then stored with the job execution):

```yaml
# config/packages/yokai_batch.yaml
yokai_batch:
    logging:
        type: memory   # memory (default) | null | stream | service
```

To persist logs to files (requires `yokai/batch-monolog`):

```yaml
yokai_batch:
    logging:
        type: stream
        stream:
            directory: '%kernel.logs_dir%/batch'
            sub_directories: 0        # subdirectory depth (0 = flat)
            chars_per_directory: 2    # characters in each subdirectory name
            processors: []            # Monolog processor service ids
            formatter: ~              # Monolog formatter service id (optional)
```

The directory must be shared by every process that launches, executes or displays job executions
(web server, Messenger workers, etc.).
Job executions stored before the switch keep the logs they were stored with, and remain readable.

To use a custom service implementing `JobExecutionLoggerFactoryInterface`:

```yaml
yokai_batch:
    logging:
        type: service
        service: App\Batch\MyJobExecutionLoggerFactory
```

---

### Symfony bundle configuration — storage DSN

The `storage` key of the `yokai_batch` bundle now accepts a **DSN string** as a shorthand:

```yaml
# 1.x — new shorthand DSN form
yokai_batch:
    storage: 'filesystem://%kernel.project_dir%/var/batch'
    # or
    storage: 'dbal://default?table=yokai_batch_job_execution'
    # or
    storage: 'service://?id=App\BatchStorage\MyCustomStorage'
```

The existing verbose forms (`storage.filesystem`, `storage.dbal`, `storage.service`) continue to
work and require no change.

---

### Symfony bundle configuration — UI pagination

New options let you tune the job list UI pagination:

```yaml
# 1.x — default values shown
yokai_batch:
    ui:
        pagination:
            page_size: 20   # number of executions per page
            page_range: 2   # number of page links shown on each side of the current page
```

---

### Symfony bundle configuration — UI templates for Bootstrap 5 and SonataAdminBundle 4 (BREAKING)

#### `bootstrap5` replaces `bootstrap4`, and is the default

The `bootstrap4` templates and the `bootstrap4` shortcut of the `ui.templating` option are removed.
The new `bootstrap5` templates are used by default: they have the same pages, blocks and job name dedicated
templates.

```diff
 yokai_batch:
     ui:
-        templating: bootstrap4
+        templating: bootstrap5 # or remove the line: this is the default
```

The same goes for the long form, used to configure your own base template:

```diff
 yokai_batch:
     ui:
         templating:
-            prefix: '@YokaiBatch/bootstrap4'
+            prefix: '@YokaiBatch/bootstrap5'
             base_template: 'admin/layout.html.twig'
```

The bundle rejects the `bootstrap4` shortcut and the `@YokaiBatch/bootstrap4` prefix with an error that points
to this guide.

The bundle still ships no assets: your base template must load Bootstrap 5.2 or later, both its CSS and
`bootstrap.bundle.js` (the job execution page uses its tabs).
Font Awesome is no longer needed: the templates use no icon, and every button has a label.
The filter form is rendered with Symfony's `bootstrap_5_layout.html.twig` form theme, whatever your
`twig.form_themes`.

**Action required** if you override templates in `templates/bundles/YokaiBatchBundle/bootstrap4/`:
move them to `templates/bundles/YokaiBatchBundle/bootstrap5/`, replace `@YokaiBatch/bootstrap4/` with
`@YokaiBatch/bootstrap5/` in their `extends` and `include` tags, and update their markup:

| `bootstrap4` | `bootstrap5` |
|--------------|--------------|
| `data-toggle="tab"` | `data-bs-toggle="tab"` |
| `badge badge-{color}` | `badge text-bg-{color}` |
| `sr-only` | `visually-hidden` |
| `btn btn-sm btn-default` | `btn btn-sm btn-outline-secondary` |
| `<div class="nav-tabs-custom">` around the tabs | removed: tabs are direct children of `.job-show` |
| `<i class="fa fa-…">` in buttons | removed |

Overrides written for 0.8 must also follow the [`BatchStatus` enum change](#batchstatus-is-now-a-backed-enum-breaking):
in `_status.html.twig` for instance, compare `execution.status.name` with case names (`'Pending'`, `'Failed'`…)
instead of `constant('PENDING', execution.status)` and `execution.status.value`, and translate
`execution.status.name|lower` instead of `execution.status|lower`.

To keep the Bootstrap 4 rendering:

1. copy the
   [last `bootstrap4` templates](https://github.com/yokai-php/batch-src/tree/c08fbcf754c822f6b7ecb17195b44c5d8d140fb8/src/batch-symfony-framework/src/Resources/views/bootstrap4)
   into your application, for instance to `templates/batch/bootstrap4/`
   (the 0.8 templates do not work with 1.0: they read `BatchStatus` constants, which are gone);
2. replace `@YokaiBatch/bootstrap4/` with `batch/bootstrap4/` in these templates;
3. merge your overrides from `templates/bundles/YokaiBatchBundle/bootstrap4/`, job name dedicated templates
   included, into `templates/batch/bootstrap4/`: the bundle override directory is no longer read;
4. keep `bootstrap_4_layout.html.twig` in your `twig.form_themes`: these templates do not set the form theme
   of the filter;
5. configure the prefix:

```yaml
yokai_batch:
    ui:
        templating:
            prefix: 'batch/bootstrap4'
            base_template: 'base.html.twig' # or your own base template
```

New UI features only come to the `bootstrap5` templates.

#### `sonata` is renamed `sonata4`

The `sonata` shortcut of the `ui.templating` option is renamed after the SonataAdminBundle major version it
supports, so that templatings for the next versions can come next to it. There is no `sonata` alias:
the bundle rejects the `sonata` shortcut and the `@YokaiBatch/sonata` prefix with an error that points
to this guide.

```diff
 yokai_batch:
     ui:
-        templating: sonata
+        templating: sonata4
```

The templates moved from `@YokaiBatch/sonata/` to `@YokaiBatch/sonata4/`.
**Action required** if you override them: move `templates/bundles/YokaiBatchBundle/sonata/` to
`templates/bundles/YokaiBatchBundle/sonata4/`, and replace `@YokaiBatch/sonata/` with
`@YokaiBatch/sonata4/` in their `extends` and `include` tags.

#### `SonataAdminTemplating` takes the templates prefix

`SonataAdminTemplating` no longer hardcodes its templates location: its constructor takes the prefix as
second argument. The service registered by the bundle passes `@YokaiBatch/sonata4`.

```diff
 new SonataAdminTemplating(
     $templateRegistry,
+    '@YokaiBatch/sonata4',
 );
```

---

### Concrete classes are now `final` and/or `readonly` (BREAKING for subclasses)

As part of the PHP 8.2 modernization, **all concrete classes** in the codebase have been made `final`
and/or `readonly` wherever that was appropriate. Classes that were only marked `@final` in their
docblock now enforce it at the language level.

**Action required:** If you extend any concrete class from this library, refactor your code to use
composition instead. Extending `final` classes or `readonly` classes is a PHP compile error.

---

### `BatchStatus` is now a backed enum (BREAKING)

`BatchStatus` has been converted from a `readonly class` with integer constants to a PHP 8.1
`backed int enum`.

#### Before / After

```diff
-use Yokai\Batch\BatchStatus;

-$status = new BatchStatus(BatchStatus::PENDING);
-$status->getValue(); // int
-(string) $status;    // "PENDING"

+$status = BatchStatus::Pending;
+$status->value;  // int (1)
+$status->name;   // "Pending"
```

#### Removed

| Removed | Replacement |
|---------|-------------|
| `BatchStatus::PENDING` (int constant) | `BatchStatus::Pending` (enum case) |
| `BatchStatus::RUNNING` | `BatchStatus::Running` |
| `BatchStatus::STOPPED` | `BatchStatus::Stopped` |
| `BatchStatus::COMPLETED` | `BatchStatus::Completed` |
| `BatchStatus::ABANDONED` | `BatchStatus::Abandoned` |
| `BatchStatus::FAILED` | `BatchStatus::Failed` |
| `BatchStatus::__construct(int $value)` | — |
| `BatchStatus::getValue(): int` | `BatchStatus->value` (enum property) |
| `BatchStatus::is(int $value): bool` | `=== BatchStatus::CaseName` |
| `BatchStatus::isOneOf(int ...$values): bool` | `in_array($status, [...], true)` |
| `BatchStatus::__toString()` | `BatchStatus->name` |

#### Signature changes

```diff
-JobExecution::setStatus(BatchStatus $status)   // was: setStatus(int $value)
-ExceptionEvent::getStatus(): BatchStatus       // was: getStatus(): int (via BatchStatus object)
-ExceptionEvent::setStatus(BatchStatus $status) // was: setStatus(int $value)

// QueryBuilder / Query
-QueryBuilder::statuses(int ...$statuses): self
+QueryBuilder::statuses(BatchStatus ...$statuses): self

-Query::statuses(): int[]
+Query::statuses(): BatchStatus[]
```

#### Usage example

```php
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\BatchStatus;

$storage->purge(
    (new QueryBuilder())
        ->statuses(BatchStatus::Failed, BatchStatus::Abandoned)
        ->getQuery()
);
```

---

### `SortDirection` is now a backed enum (BREAKING)

The `SORT_BY_*` string constants on `Query` have been removed and replaced by the
`SortDirection` backed string enum.

#### Before / After

```diff
-use Yokai\Batch\Storage\Query;
+use Yokai\Batch\Storage\SortDirection;

-(new QueryBuilder())->sort(Query::SORT_BY_END_DESC);
+(new QueryBuilder())->sort(SortDirection::EndDesc);
```

#### Removed

| Removed | Replacement |
|---------|-------------|
| `Query::SORT_BY_START_ASC` | `SortDirection::StartAsc` |
| `Query::SORT_BY_START_DESC` | `SortDirection::StartDesc` |
| `Query::SORT_BY_END_ASC` | `SortDirection::EndAsc` |
| `Query::SORT_BY_END_DESC` | `SortDirection::EndDesc` |

#### Signature changes

```diff
-QueryBuilder::sort(string $by): self  // threw UnexpectedValueException on invalid values
+QueryBuilder::sort(SortDirection $by): self

-Query::sort(): string|null
+Query::sort(): SortDirection|null
```

---

### New method: `QueryableJobExecutionStorageInterface::purge()` (BREAKING for custom implementations)

A new method has been added to `QueryableJobExecutionStorageInterface`:

```php
public function purge(Query $query): void;
```

It deletes **all** job executions that match the given query.

> **Note:** `limit` and `offset` from the `Query` are intentionally ignored — every matching
> execution is deleted, regardless of pagination settings.

#### Usage

```php
use Yokai\Batch\Storage\QueryBuilder;

// Delete all failed "import" executions
$storage->purge(
    (new QueryBuilder())
        ->jobs(['import'])
        ->statuses(BatchStatus::Failed)
        ->getQuery()
);
```

#### Impact on custom implementations

If you have a class that implements `QueryableJobExecutionStorageInterface`, you must add a `purge()` method:

```php
public function purge(Query $query): void
{
    // Delete all executions matching $query (ignore $query->getLimit() / $query->getOffset())
}
```

The built-in `DoctrineDBALJobExecutionStorage` and `FilesystemJobExecutionStorage` already implement this method — no action required if you use either of them.

---

### New method: `QueryableJobExecutionStorageInterface::overview()` (BREAKING for custom implementations)

A new method has been added to `QueryableJobExecutionStorageInterface`:

```php
/** @return iterable<JobExecutionOverview> */
public function overview(Query $query): iterable;
```

It returns the same executions as `query()`, filtered, sorted and paginated the same way,
but as a `Yokai\Batch\Storage\JobExecutionOverview`: id, job name, status, start, end and launch dates only.
Parameters, summary, failures, warnings, child executions and logs are not loaded.
`query()` is unchanged, and still returns complete `JobExecution` objects.

An overview is not a `JobExecution`, so it cannot be stored: call `retrieve()` to get the complete execution.
`JobExecution` and `JobExecutionOverview` both implement the new `Yokai\Batch\Storage\JobExecutionOverviewInterface`.

#### Impact on custom implementations

If you have a class that implements `QueryableJobExecutionStorageInterface`, you must add an `overview()` method.
The simplest one maps the result of `query()`:

```php
use Yokai\Batch\Storage\JobExecutionOverview;

public function overview(Query $query): iterable
{
    foreach ($this->query($query) as $execution) {
        yield JobExecutionOverview::fromJobExecution($execution);
    }
}
```

The built-in `DoctrineDBALJobExecutionStorage`, `FilesystemJobExecutionStorage` and `InMemoryJobExecutionStorage`
already implement this method — no action required if you use one of them.

`FilesystemJobExecutionStorage::query()` now returns a generator instead of an array:
it reads the files of the requested page one at a time, while you iterate it.
It can be iterated only once, and it cannot be counted or accessed by index:
wrap it with `iterator_to_array()` if you need an array (`DoctrineDBALJobExecutionStorage::query()` already returned a generator).

#### Symfony bundle: the list of executions shows overviews

The list of the user interface now calls `overview()` instead of `query()`.

- **Voters**: in the list, the subject of the `view` and `logs` attributes is a `JobExecutionOverview`,
  no longer a `JobExecution`. On the page of an execution, it is still the `JobExecution`.
  A voter that checks `$subject instanceof JobExecution` denies access to every execution of the list:
  check `$subject instanceof JobExecutionOverviewInterface` instead, and only use its getters
  (`getId()`, `getJobName()`, `getStatus()`, `getStartTime()`, `getEndTime()`, `getLaunchedAt()`).
  Check the **interface**, not the `JobExecutionOverview` class: a `JobExecution` is not a `JobExecutionOverview`,
  so a voter checking the class would grant access in the list, and deny it on the page of the execution.
  If your voter decides on something else, like the parameters of the execution
  (`$subject->getParameters()`), either retrieve the complete execution in the voter
  (`$storage->retrieve($subject->getJobName(), $subject->getId())`, one read per listed execution),
  or deny access in the list and decide on the page of the execution, where the subject is the `JobExecution`.
- **Twig functions**: `yokai_batch_grant_view()` and `yokai_batch_grant_logs()` accept a `JobExecutionOverviewInterface`.
  `yokai_batch_grant_traces()` still requires a `JobExecution`.
- **`JobSecurity`**: `denyAccessUnlessGrantedView()` and `denyAccessUnlessGrantedLogs()` accept a
  `JobExecutionOverviewInterface`.
- **Templates**: if you override `list.html.twig`, `executions` contains `JobExecutionOverview` objects.
  `execution.id`, `execution.jobName`, `execution.status`, `execution.startTime`, `execution.endTime`
  and `execution.launchedAt` still work; anything else (`execution.summary`, `execution.warnings`,
  `execution.parameters`, …) does not: display it on the page of the execution instead.
  The `_status.html.twig` and `_job-name.html.twig` partials receive either type.

```diff
-if (!$subject instanceof JobExecution) {
+if (!$subject instanceof JobExecutionOverviewInterface) {
     return $attribute === 'JOB_LIST';
 }
```

---

### OpenSpout — `HeaderStrategy` and `SheetFilter` interface changes (BREAKING)

The two interfaces have new, intentional public contracts. The previous `@internal` methods have been removed.

#### `HeaderStrategy`

`setHeaders()` and `getItem()` are replaced by a single method:

```diff
-public function setHeaders(array $headers): bool;
-public function getItem(array $row): array;
+public function process(array $row, bool $isFirstRow): array|null;
```

`process()` receives the raw row and whether it is the first row of the sheet. Return `null` to skip the row (e.g. it is a header row), or return an array to yield it as an item.

#### `SheetFilter`

`list()` is replaced by `accepts()`:

```diff
-public function list(ReaderInterface $reader): Generator;
+public function accepts(SheetInterface $sheet): bool;
```

`accepts()` receives a single sheet and returns whether it should be read.

---

### Stricter checks on invalid values (BREAKING for invalid usages)

Some components used to accept invalid values silently. They now throw an
`Yokai\Batch\Exception\UnexpectedValueException`.

| Component | Invalid value | Before |
|-----------|---------------|--------|
| `FilterUniqueProcessor` | the closure returns a value that cannot be cast to string (array, non `Stringable` object) | an array was cast to `"Array"` (with a PHP warning), so every such item was considered a duplicate of the first one |
| `Summary::increment()` | the current value is not numeric | a boolean or a leading-numeric string (`"5abc"`) was incremented |
| `RunJobCommand` | the JSON configuration has non string keys, a JSON list for instance (`'["value"]'`) | the list was passed to the job as parameters named `0`, `1`… |

**Action required:** none if your jobs only use valid values. Otherwise, make the `FilterUniqueProcessor`
closure return a scalar, a `Stringable` or `null`, only increment numeric summary values, and pass a JSON
object to `yokai:batch:run`.
