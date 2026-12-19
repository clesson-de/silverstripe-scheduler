# silverstripe-scheduler

Centralised task scheduler for **Silverstripe 6**.

Instead of setting up a separate system cron for every `BuildTask`, this
module manages a list of scheduled jobs that is maintained in the CMS. A
single server cron calls the master runner every few minutes. The runner
determines which jobs are due and starts each due job in an **isolated
subprocess**, so errors and timeouts of one job do not block the jobs after
it.

## Requirements

- PHP 8.5 or newer (`^8.5`).
- Silverstripe CMS **6.x** (`silverstripe/framework ^6.0` and
  `silverstripe/admin ^3.0`).
- `clesson-de/silverstripe-gridfield-pro ^2` (history) and
  `clesson-de/silverstripe-hints ^1` (health check hints).

---

## Features

- **Live job list** (`SchedulerJobsField`): a custom, script-driven table
  instead of a GridField. It shows an icon per task, the task name with its
  description below, the schedule in plain language ("daily at 02:00",
  "Mon–Fri at 06:30") with the next run, and the last run with duration and
  status (error message as tooltip). Disabled jobs are shown struck through.
  The state is reloaded from the server every 10 seconds (every 1.5 seconds
  while a job is running), without a page reload.
- **History toolbar** with a left-aligned search over task class names, job
  descriptions, output and error output. It uses the same Enter/X controls
  and keeps the existing history limit and sorting. A status dropdown
  combines with the search to show successful or failed runs; "All statuses"
  removes this restriction and includes running, pending, skipped and
  timed-out runs.
- **Lazy-loaded history**: the runs are fetched when the history tab is
  opened, so the scheduler and job forms open quickly even with many runs.
  The history in the scheduler shows 20 runs per page.
- **CMS administration** via `SingleRecordAdmin`, not `ModelAdmin`.
- **User-friendly cron editor** (`CronScheduleField`) with presets (every X
  minutes / hourly / daily / weekly / monthly), weekday chips and a live
  preview. It stores a standard cron expression internally.
- **Public holiday option**: "Skip on public holidays" can be enabled per
  job (`GermanHolidays` service, Gauss Easter algorithm, no external
  dependencies).
- **Drag & drop sorting, editing, deleting and adding** directly in the
  list. While a job is running, sorting, deleting and adding are locked, both
  in the browser and on the server (HTTP 409).
- **"Run job now" (▶) per row** and **"Run all tasks in sequence"** with a
  segmented progress bar (one colour per task, width proportional to the last
  runtime). The running row is highlighted.
- **Stop a running job**: while a job runs, its status shows a spinner and the
  ▶ button turns into an X that stops the job after a confirmation. The run is
  stored as "Cancelled", which is no failure: no email, no automatic disabling.
- **Automatic disabling**: after `max_consecutive_failures` failures in a
  row (default 5, `0` = no limit, not recommended) a job is disabled. A
  successful run resets the counter; timeouts count as failures. The list
  then shows "disabled automatically" with the time, the last error as a
  tooltip and a "Re-enable" button. A hint also appears above the list, and
  the history entry records the deactivation.
- **Email on failure** to the members selected under "Settings", for
  automatic and manual runs, but only on the first failure of a series and
  once more when the job is disabled automatically. Test runs of a disabled
  job send no email.
- **Health check in the CMS**: hints appear above the job list
  (`HintField` from `clesson-de/silverstripe-hints`, red for errors, yellow
  for warnings) when `cli_user_email` is missing for the runner or the
  executor or matches no member, or when the server cron has not called the
  runner for more than 7 minutes (or never). For this, the runner stores a
  heartbeat on every call (`SchedulerConfig.RunnerLastSeenAt`). Manual runs
  in the CMS do not count. Automatically disabled jobs are reported as well.
- **Configurable appearance per task** (icon, colour) via YAML on the task
  class, with a default icon of its own.
- **Subprocess isolation**: every job runs in its own `sake` call; fatal
  errors or segfaults affect only that job.
- **Timeout per job** (`MaxRuntimeSeconds`).
- **Stale detection**: jobs that hang are marked as `TIMEOUT` automatically
  once their timeout has passed, and are released again.
- **Global lock**: prevents overlap when a runner pass takes longer than the
  cron interval.
- **History** of all runs (status, exit code, duration, stdout/stderr),
  viewable in the CMS, per job and globally.

---

## Installation

```bash
composer require clesson-de/silverstripe-scheduler
sake db:build --flush
```

Server cron (example: every 5 minutes):

```
*/5 * * * * /path/to/project/vendor/bin/sake tasks:scheduler-run >/dev/null 2>&1
```

---

## Configuration

Example `app/_config/scheduler.yml`:

```yaml
Clesson\Silverstripe\Scheduler\Tasks\SchedulerRunTask:
  cli_user_email: 'admin@example.com'

Clesson\Silverstripe\Scheduler\Tasks\ScheduledJobExecuteTask:
  cli_user_email: 'admin@example.com'

Clesson\Silverstripe\Scheduler\Services\JobRunnerService:
  default_subprocess_timeout: 900
  sake_binary: ''            # empty = auto-detect $BASE_PATH/vendor/bin/sake
  php_binary: ''             # empty = PHP command line binary of the website's version

Clesson\Silverstripe\Scheduler\Services\SchedulerHealthCheck:
  runner_max_age_minutes: 7  # after this the server cron counts as failed

Clesson\Silverstripe\Scheduler\Models\ScheduledJob:
  max_consecutive_failures: 5  # failures in a row before disabling; 0 = no limit

Clesson\Silverstripe\Scheduler\Forms\SchedulerJobsField:
  refresh_seconds: 10        # job list refresh while idle
  running_poll_ms: 1500      # refresh while a job is running
```

The `cli_user_email` belongs to a CMS user with the permissions the
targeted BuildTasks need. The runner sets this user via
`Security::setCurrentUser()` before it runs the target task. The same email
is propagated to the target task via `Config::modify()`, so tasks with their
own `cli_user_email` config do not have to be maintained separately.

### Appearance per task

Optionally, any `BuildTask` class, including ones from other modules, can
define how it appears in the job list:

```yaml
SilverStripe\Dev\Tasks\CleanupTestDatabasesTask:
  scheduler_icon: 'font-icon-trash'                   # Silverstripe admin icon …
  # scheduler_icon: 'vendor/module:client/icons/task.svg'  # … or image/module resource
  scheduler_color: '#20c997'                          # icon and progress colour
```

Without `scheduler_icon` a default icon (a terminal with `>_`) is shown;
without `scheduler_color` a colour from `SchedulerJobsField.palette` is used.

### Email design

The failure email uses the template
`Clesson/Silverstripe/Scheduler/Email/FailureNotification.ss`. To give it your
own design, create a template with the same path in `app/templates/` (not in a
theme: emails are also sent while the CMS themes are active). Available
values: `$Subject`, `$JobTitle`, `$StatusLabel`, `$Intro`, `$Message` (error
output, may be empty) and `$Outro`.

---

## Usage

1. Open **"Scheduler"** in the CMS.
2. On the **Jobs** tab, create a new entry:
   - **Description** (optional): free text.
   - **Task**: dropdown with all registered `BuildTask` classes (except the
     runner and the executor themselves, which would cause endless loops).
   - **Schedule**: configure it with the `CronScheduleField` editor.
   - **Skip on public holidays** (optional).
   - **Max runtime** (`0` = unlimited).
   - **Enabled**: toggle.
   - **Order**: drag & drop in the list.
3. The master runner does the rest. Results end up on the **History** tab.

The server cron must call the master runner every 5 minutes:

```
*/5 * * * * /path/to/project/vendor/bin/sake tasks:scheduler-run
```

If the cron is missing or has stopped, the job list points this out after
7 minutes (`SchedulerHealthCheck.runner_max_age_minutes`).

---

## Architecture

```
Server cron  ──►  sake tasks:scheduler-run
                       │
                       ▼
                  SchedulerRunTask
                       │
                       ▼
                  JobRunnerService::runDueJobs()
                       │
                       ├─► global file lock
                       │
                       ├─► for each due job:
                       │     subprocess: sake tasks:scheduled-job-execute --jobID=X [--runID=Y]
                       │        │
                       │        ▼
                       │     ScheduledJobExecuteTask
                       │        │
                       │        ▼
                       │     $task = Injector::create($job->TaskClass)
                       │     $task->run($input, new PolyOutput(..., new BufferedOutput()))
                       │
                       └─► per run: ScheduledJobRun with status, duration,
                                    exit code, stdout, stderr
```

`JobRunnerService::dispatchJobDetached()` additionally starts a job fully
detached in the background. Both UI buttons use it, so the backend does not
wait for the task to finish.

---

## Folder structure

```
silverstripe-scheduler/
├── _config/config.yml           # extra_requirements + JobRunnerService defaults
├── _config.php
├── client/dist/                 # shipped assets (composer vendor-expose)
│   ├── CronScheduleField.js/.css
│   └── SchedulerJobsField.js/.css  # live job list
├── lang/                        # en, de, fr, it, nl, es
├── templates/                   # SchedulerJobsField.ss (mount point), FailureNotification.ss (email)
└── src/
    ├── Admins/SchedulerAdmin.php
    ├── Constants/JobStatus.php
    ├── Forms/
    │   ├── CronScheduleField.php
    │   ├── SchedulerJobsField.php        # live job list + JSON endpoints
    │   ├── GridFieldConfig_RunsInSchedulerAdmin.php
    │   ├── GridFieldConfig_RunsInScheduledJob.php
    │   └── GridField/GridFieldFilter_RunStatus.php
    ├── Models/
    │   ├── SchedulerConfig.php   # single record
    │   ├── ScheduledJob.php
    │   └── ScheduledJobRun.php
    ├── Services/
    │   ├── JobRunnerService.php
    │   ├── JobCancellationService.php    # stops running jobs
    │   ├── DetachedRunMonitor.php        # notices crashed manual runs
    │   ├── CronDescriber.php             # cron expression → plain language
    │   ├── FailureNotificationService.php  # emails on failure / deactivation
    │   ├── JobOutcomeService.php         # failure counter + automatic disabling
    │   ├── SchedulerHealthCheck.php      # CLI user + runner heartbeat
    │   └── GermanHolidays.php
    └── Tasks/
        ├── SchedulerRunTask.php          # command: tasks:scheduler-run
        └── ScheduledJobExecuteTask.php   # command: tasks:scheduled-job-execute
```

---

## Developer notes

If you work on the module itself or extend it, keep the following in mind.

### BuildTask is the SS6 API

- `protected static string $commandName` (**not** `$segment`, which is
  SS4/5 legacy) sets the task name. For the CLI, Silverstripe adds the prefix
  `tasks:` automatically: `$commandName = 'scheduler-run'` becomes
  `sake tasks:scheduler-run`. The prefix does not belong in `$commandName`.
  Without `$commandName` the name is derived from the fully qualified class
  name. The CLI examples use the canonical name with `tasks:` instead of the
  browser path `dev/tasks/…`.
- The signature is `run(InputInterface $input, PolyOutput $output): int`.
  To run a target task inside your own task, wrap a `BufferedOutput` in a
  `PolyOutput`:
  ```php
  $capture = new BufferedOutput();
  $output = new PolyOutput(PolyOutput::FORMAT_ANSI, $verb, false, $capture);
  $task->run($input, $output);
  ```
- The return type of `validate()` is
  `SilverStripe\Core\Validation\ValidationResult`.

### `sake` CLI calls

**Never** wrap the arguments in quotes; Symfony Console would interpret the
whole string as the command name:

```php
// WRONG:
sprintf('%s "tasks:scheduled-job-execute --jobID=%d"', $sake, $id);
// RIGHT:
sprintf('%s tasks:scheduled-job-execute --jobID=%d', $sake, $id);
```

Detached calls run as:

```
(trap "" HUP; … <php> <sake> tasks:scheduled-job-execute --jobID=X --runID=Y; code=$?; echo; echo "[scheduler-exit] $code") > /tmp/…log 2>&1 &
```

The command uses shell built-ins only, because the web server of some hosting
providers finds no `nohup`.

`Process::run()` returns immediately because the shell forks and exits. The
last line tells `DetachedRunMonitor` that the process has ended. If the run has
no result by then, it is booked as failed with the output of the process, e.g.
when the server started the wrong PHP version. In that case, set
`JobRunnerService.php_binary` to the right one.

### Registering a new task

Having a `BuildTask` in the project is enough. It appears in the task
dropdown automatically once it is registered in the class manifest. The
runner and the executor filter themselves out, so endless loops are not
possible.

If your task uses its own `cli_user_email` config, there is nothing else to
do: the executor propagates its email via
`Config::modify()->set($taskClass, 'cli_user_email', $email)` before calling
`run()`.

### Frontend assets

- Vanilla JS, no build step, no framework. The files live directly in
  `client/dist/` and are published by Composer via `extra.expose`.
- After changing assets: run `composer vendor-expose` and clear the browser
  cache if needed (Silverstripe does not append an `?m=…` query).
- Assets are loaded via `LeftAndMain.extra_requirements_*` in
  `_config/config.yml`. They are plain module assets without a dependency on
  framework JS.

### SchedulerJobsField

Extends `GridField` only to reuse `GridFieldDetailForm` for the routes
`item/<ID>/edit` and `item/new`; no GridField markup is rendered. The
template only provides a mount point with the client configuration (URLs,
security token, translations, initial state); `SchedulerJobsField.js`
builds the rest.

Endpoints relative to the field URL (`admin/scheduler/EditForm/field/Jobs/…`):

| Route        | Method | Purpose                                                |
| ------------ | ------ | ------------------------------------------------------ |
| `state`      | GET    | State of all jobs (polling).                           |
| `start/$ID`  | POST   | Start the job in a detached subprocess.                |
| `cancel/$ID` | POST   | Stop the running job; 409 if that was not possible.    |
| `sort`       | POST   | New order (`ids[]`); 409 while a job is running.       |
| `delete/$ID` | POST   | Delete the job; 409 while a job is running.            |
| `enable/$ID` | POST   | Re-enable the job and reset its failure counter.       |

The action must not be called `run`: Silverstripe's `RequestHandler` refuses
that name with a 403, even if it is listed in `allowed_actions`.

`JobCancellationService` finds the processes of a run in `/proc`, or with `ps`
where that does not exist, by their exact command line (path of `sake`, job ID,
run ID) and stops them with `kill`. This
needs an absolute path to `sake`, and the web server has to see the processes:
if the cron runs as another user or in another container, stopping fails with
a message and the job keeps running. Processes the task itself has started
are not stopped.

`JobOutcomeService` records the outcome of every run exactly once: the
executor after the run, the runner only if the executor crashed or timed
out, and the stale detection for runs that hang.

POST requests need the security token. A `RunningSince` lock counts as
stale when it is older than `MaxRuntimeSeconds` (or
`JobRunnerService.default_subprocess_timeout`) plus 60 seconds, so a crashed
subprocess does not lock the list permanently.

### CronScheduleField

- Converts user input into a standard cron expression
  (`*/15 * * * *`, `0 3 * * *`, …).
- The widget is purely client-side; the PHP part is a slim subclass of
  `TextField` that loads the assets.
- Before saving, the string is additionally validated with
  `Cron\CronExpression::isValidExpression()`.
- Round-trip parsing in JS supports the 5 presets; unknown expressions fall
  back to advanced mode (direct input).

### Public holidays

`GermanHolidays::isHoliday(\DateTimeInterface $d): bool` covers the 9
nationwide statutory public holidays in Germany. Easter-related dates come
from the Gauss Easter algorithm, so the `ext-calendar` extension is not
needed. State- or company-specific holidays can be added via an extension
or a subclass.

### Detached subprocesses & operating system

Starting jobs in the background only works on Unix (Linux, macOS, WSL, DDEV
containers). On plain Windows without WSL the detached mode does **not**
work; use the synchronous `runDueJobs()` via cron there.

### Composer path repos & class manifest

If the module is mapped into a Silverstripe project during development via a
path repo with `symlink: true`, class manifest duplicates can occur
(Silverstripe scans both the project root and `vendor/`). Remedy: declare
the module as `replace` in the root `composer.json` and remove the path repo
once it is unchanged.

### Translations

The CMS is available in English, German, French, Italian, Dutch and
Spanish. All CMS strings are maintained via `_t(__CLASS__ . '.KEY', 'Default')`
in `lang/en.yml`, `de.yml`, `fr.yml`, `it.yml`, `nl.yml` and `es.yml`. When
adding or changing a key, update all six files with the same keys in the same
order; `TranslationFilesTest` fails on missing or extra keys and on changed
placeholders.

---

## Limitations

- Smallest resolution: the interval of the server cron (typically 5 min).
- Long-running jobs do not block other jobs, but the master runner waits
  for them to finish. For jobs longer than the cron interval, set
  `MaxRuntimeSeconds` deliberately.
- No multi-node locking: if several app servers run the same cron, you need
  additional synchronisation via a file share or a DB lock.

---

## License

This module is released under the BSD 3-Clause License; see [LICENSE](LICENSE).
