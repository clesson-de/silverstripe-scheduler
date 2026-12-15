# silverstripe-scheduler

Zentralisierter Task-Scheduler für **Silverstripe 6**.

Statt für jeden `BuildTask` einen eigenen System-Cron anzulegen, verwaltet
dieses Modul eine im CMS pflegbare Liste geplanter Jobs. Ein einziger
Server-Cron ruft alle paar Minuten den Master-Runner auf, der ermittelt,
welche Jobs fällig sind, und startet jeden fälligen Job in einem
**isolierten Subprozess** — Fehler und Timeouts einzelner Jobs blockieren
dadurch keine nachfolgenden Jobs.

## Voraussetzungen / Supported versions

- PHP 8.5 oder neuer (`^8.5`).
- SilverStripe CMS **6.x** (`silverstripe/framework ^6.0` und
  `silverstripe/admin ^3.0`).
- `clesson-de/silverstripe-gridfield-pro ^2` (Verlauf) und
  `clesson-de/silverstripe-hints ^1` (Hinweise der Funktionsprüfung).

---

## Features

- **Live-Job-Liste** (`SchedulerJobsField`) — eigene, skriptgesteuerte
  Tabelle statt GridField: Icon pro Task, Taskname mit Beschreibung darunter,
  Zeitplan im Klartext („täglich um 02:00 Uhr“, „Mo–Fr um 06:30 Uhr“) mit
  nächstem Lauf, letzter Lauf mit Dauer und Status (Fehlermeldung als
  Tooltip). Deaktivierte Jobs erscheinen durchgestrichen. Der Zustand wird
  alle 10 Sekunden (während eines Laufs alle 1,5 Sekunden) vom Server
  nachgeladen, ohne Seiten-Reload.
- **History toolbar** with a left-aligned search over task class names, job
  descriptions, output and error output. Uses the same Enter/X controls and
  retains the existing history limit and sorting. A status dropdown combines
  with the search to show successful or failed runs; "All statuses" removes
  this restriction and includes running, pending, skipped and timed-out runs.
- **CMS-Verwaltung** über `SingleRecordAdmin` — kein `ModelAdmin`.
- **Benutzerfreundlicher Cron-Editor** (`CronScheduleField`) mit Presets
  (alle X Minuten / stündlich / täglich / wöchentlich / monatlich),
  Wochentag-Chips und Live-Preview. Speichert intern eine
  Standard-Cron-Expression.
- **Feiertagsoption**: pro Job kann „an deutschen Feiertagen überspringen"
  aktiviert werden (`GermanHolidays`-Service, Gauß-Osterformel — keine
  externen Dependencies).
- **Sortieren per Drag & Drop, Bearbeiten, Löschen, Hinzufügen** direkt in
  der Liste. Solange ein Job läuft, sind Sortieren, Löschen und Hinzufügen
  gesperrt — im Browser und serverseitig (HTTP 409).
- **„Jetzt ausführen“ (▶) pro Zeile** und **„Alle Tasks nacheinander
  ausführen“** mit segmentierter Progressbar (Farbe pro Task, Breite
  proportional zur letzten Laufzeit). Die laufende Zeile wird hervorgehoben,
  das Icon zeigt ⏳ und danach ✓ bzw. ✗.
- **Automatische Deaktivierung** — nach `max_consecutive_failures`
  Fehlschlägen in Folge (Standard 5, `0` = kein Limit, nicht empfohlen) wird
  ein Job deaktiviert. Ein erfolgreicher Lauf setzt den Zähler zurück,
  Zeitüberschreitungen zählen als Fehlschlag. In der Liste steht dann
  „automatisch deaktiviert“ mit Zeitpunkt, der letzte Fehler im Tooltip und
  ein Button „Wieder aktivieren“; zusätzlich erscheint ein Hinweis über der
  Liste, und der Verlaufseintrag vermerkt die Deaktivierung.
- **E-Mail bei Fehlern** an die unter „Einstellungen“ hinterlegten
  Mitglieder — für automatische und manuelle Läufe, aber nur beim ersten
  Fehlschlag einer Serie und noch einmal bei der automatischen
  Deaktivierung. Testläufe eines deaktivierten Jobs schicken keine Mail.
- **Funktionsprüfung im CMS** — über der Job-Liste erscheinen Hinweise
  (`HintField` aus `clesson-de/silverstripe-hints`, rot für Fehler, gelb für
  Warnungen), wenn
  `cli_user_email` für Runner oder Executor fehlt bzw. zu keinem Mitglied
  passt, oder wenn der Runner länger als 7 Minuten nicht mehr vom Server-Cron
  aufgerufen wurde (bzw. noch nie). Der Runner speichert dazu bei jedem
  Aufruf ein Lebenszeichen (`SchedulerConfig.RunnerLastSeenAt`). Manuelle
  Läufe im CMS zählen dafür nicht. Automatisch deaktivierte Jobs werden
  ebenfalls gemeldet.
- **Darstellung pro Task konfigurierbar** (Icon, Farbe) per YAML auf der
  Task-Klasse, mit eigenem Default-Icon.
- **Subprozess-Isolation**: jeder Job läuft in einem eigenen
  `sake`-Aufruf; Fatal-Errors oder Segfaults betreffen nur den Job selbst.
- **Timeout pro Job** (`MaxRuntimeSeconds`).
- **Stale-Detection**: hängengebliebene Jobs werden nach Ablauf ihres
  Timeouts automatisch als `TIMEOUT` markiert und wieder freigegeben.
- **Global Lock**: verhindert Overlap, wenn ein Runner-Lauf länger dauert
  als das Cron-Intervall.
- **Historie** aller Läufe (Status, Exit-Code, Dauer, stdout/stderr) im
  CMS einsehbar — pro Job und global.

---

## Installation

```bash
composer require clesson-de/silverstripe-scheduler
sake db:build --flush
```

Server-Cron (Beispiel alle 5 Minuten):

```
*/5 * * * * /path/to/project/vendor/bin/sake tasks:scheduler-run >/dev/null 2>&1
```

---

## Konfiguration / Configuration

Beispiel `app/_config/scheduler.yml`:

```yaml
Clesson\Silverstripe\Scheduler\Tasks\SchedulerRunTask:
  cli_user_email: 'admin@example.com'

Clesson\Silverstripe\Scheduler\Tasks\ScheduledJobExecuteTask:
  cli_user_email: 'admin@example.com'

Clesson\Silverstripe\Scheduler\Services\JobRunnerService:
  default_subprocess_timeout: 900
  sake_binary: ''            # leer = auto-detect $BASE_PATH/vendor/bin/sake

Clesson\Silverstripe\Scheduler\Services\SchedulerHealthCheck:
  runner_max_age_minutes: 7  # ab dann gilt der Server-Cron als ausgefallen

Clesson\Silverstripe\Scheduler\Models\ScheduledJob:
  max_consecutive_failures: 5  # Fehlschläge in Folge bis zur Deaktivierung; 0 = kein Limit

Clesson\Silverstripe\Scheduler\Forms\SchedulerJobsField:
  refresh_seconds: 10        # Aktualisierung der Job-Liste im Ruhezustand
  running_poll_ms: 1500      # Aktualisierung, solange ein Job läuft
```

### Darstellung pro Task

Optional lässt sich auf jeder `BuildTask`-Klasse — auch aus fremden Modulen —
festlegen, wie sie in der Job-Liste erscheint:

```yaml
SilverStripe\Dev\Tasks\CleanupTestDatabasesTask:
  scheduler_icon: 'font-icon-trash'                   # Silverstripe-Admin-Icon …
  # scheduler_icon: 'vendor/module:client/icons/task.svg'  # … oder Bild/Modul-Ressource
  scheduler_color: '#20c997'                          # Icon- und Fortschrittsfarbe
```

Ohne `scheduler_icon` erscheint ein Default-Icon (Terminal mit `>_`), ohne
`scheduler_color` eine Farbe aus `SchedulerJobsField.palette`.

Die `cli_user_email` gehört einem CMS-User mit den Rechten, die die
angesprochenen BuildTasks brauchen. Der Runner setzt diesen User als
`Security::setCurrentUser()`, bevor er die Ziel-Task ausführt. Die gleiche
E-Mail wird per `Config::modify()` an die Ziel-Task propagiert, damit
Tasks mit eigener `cli_user_email`-Config nicht separat gepflegt werden
müssen.

---

## Verwendung / Usage

1. Im CMS **„Scheduler"** öffnen.
2. Auf dem Tab **Jobs** einen neuen Eintrag anlegen:
   - **Beschreibung** (optional): freier Text.
   - **Task**: Dropdown mit allen registrierten `BuildTask`-Klassen (außer
     Runner und Executor selbst — sonst gäbe es Endlosschleifen).
   - **Zeitplan**: über den `CronScheduleField`-Editor konfigurieren.
   - **An Feiertagen überspringen** (optional).
   - **Max. Laufzeit** (`0` = unbegrenzt).
   - **Aktiviert**: Toggle.
   - **Reihenfolge**: per Drag & Drop in der Liste.
3. Der Master-Runner erledigt den Rest. Ergebnisse landen im Tab **Verlauf**.

Der Master-Runner muss alle 5 Minuten vom Server-Cron aufgerufen werden:

```
*/5 * * * * /pfad/zum/projekt/vendor/bin/sake tasks:scheduler-run
```

Fehlt der Cron oder ist er ausgefallen, weist die Job-Liste nach 7 Minuten
darauf hin (`SchedulerHealthCheck.runner_max_age_minutes`).

---

## Lizenz / License

Dieses Modul wird unter der MIT-Lizenz bereitgestellt; siehe [LICENSE](LICENSE).

---

## Architektur

```
Server-Cron  ──►  sake tasks:scheduler-run
                       │
                       ▼
                  SchedulerRunTask
                       │
                       ▼
                  JobRunnerService::runDueJobs()
                       │
                       ├─► globaler File-Lock
                       │
                       ├─► für jeden fälligen Job:
                       │     subprocess: sake tasks:scheduled-job-execute --jobID=X [--runID=Y]
                       │        │
                       │        ▼
                       │     ScheduledJobExecuteTask
                       │        │
                       │        ▼
                       │     $task = Injector::create($job->TaskClass)
                       │     $task->run($input, new PolyOutput(..., new BufferedOutput()))
                       │
                       └─► pro Lauf: ScheduledJobRun mit Status, Dauer,
                                     Exit-Code, stdout, stderr
```

`JobRunnerService::dispatchJobDetached()` startet einen Job zusätzlich
per `nohup … &` fully-detached — genutzt von den beiden UI-Buttons, damit
das Backend nicht auf das Ende der Task wartet.

---

## Ordnerstruktur

```
silverstripe-scheduler/
├── _config/config.yml           # extra_requirements + JobRunnerService defaults
├── _config.php
├── client/dist/                 # ausgelieferte Assets (composer vendor-expose)
│   ├── CronScheduleField.js/.css
│   └── SchedulerJobsField.js/.css  # Live-Job-Liste
├── lang/                        # de.yml, en.yml
├── templates/                   # SchedulerJobsField.ss (Mount-Point)
└── src/
    ├── Admins/SchedulerAdmin.php
    ├── Constants/JobStatus.php
    ├── Forms/
    │   ├── CronScheduleField.php
    │   ├── SchedulerJobsField.php        # Live-Job-Liste + JSON-Endpoints
    │   ├── GridFieldConfig_RunsInSchedulerAdmin.php
    │   ├── GridFieldConfig_RunsInScheduledJob.php
    │   └── GridField/GridFieldFilter_RunStatus.php
    ├── Models/
    │   ├── SchedulerConfig.php   # SingleRecord
    │   ├── ScheduledJob.php
    │   └── ScheduledJobRun.php
    ├── Services/
    │   ├── JobRunnerService.php
    │   ├── CronDescriber.php             # Cron-Ausdruck → Klartext
    │   ├── FailureNotificationService.php  # Mails bei Fehler / Deaktivierung
    │   ├── JobOutcomeService.php         # Fehlerzähler + automatische Deaktivierung
    │   ├── SchedulerHealthCheck.php      # CLI-User + Runner-Lebenszeichen
    │   └── GermanHolidays.php
    └── Tasks/
        ├── SchedulerRunTask.php          # command: tasks:scheduler-run
        └── ScheduledJobExecuteTask.php   # command: tasks:scheduled-job-execute
```

---

## Entwickler-Hinweise

Wenn du am Modul selbst arbeitest oder es erweiterst, beachte folgende
Besonderheiten:

### BuildTask ist SS6-API

- `protected static string $commandName` (**nicht** `$segment`, das ist
  SS4/5-Legacy) legt den Task-Namen fest. Silverstripe ergänzt für die CLI
  automatisch das Präfix `tasks:`: aus `$commandName = 'scheduler-run'`
  wird `sake tasks:scheduler-run`. Das Präfix gehört nicht in `$commandName`.
  Ohne `$commandName` wird der Name aus dem vollständigen Klassennamen
  abgeleitet. Die CLI-Beispiele verwenden den kanonischen Namen mit `tasks:`
  statt des Browser-Pfads `dev/tasks/…`.
- Signatur ist `run(InputInterface $input, PolyOutput $output): int`.
  Wer eine Ziel-Task innerhalb einer eigenen Task ausführt, muss
  `BufferedOutput` in ein `PolyOutput` wrappen:
  ```php
  $capture = new BufferedOutput();
  $output = new PolyOutput(PolyOutput::FORMAT_ANSI, $verb, false, $capture);
  $task->run($input, $output);
  ```
- `validate()`-Return-Type ist `SilverStripe\Core\Validation\ValidationResult`.

### `sake`-CLI-Aufrufe

Argumente **niemals** in Quotes zusammenfassen — Symfony Console würde den
ganzen String als Command-Namen interpretieren:

```php
// FALSCH:
sprintf('%s "tasks:scheduled-job-execute --jobID=%d"', $sake, $id);
// RICHTIG:
sprintf('%s tasks:scheduled-job-execute --jobID=%d', $sake, $id);
```

Detached-Aufrufe laufen als:

```
nohup <sake> tasks:scheduled-job-execute --jobID=X --runID=Y > /tmp/…log 2>&1 &
```

`Process::run()` kehrt sofort zurück, weil die Shell forkt und exit't.

### Neue Task registrieren

Es reicht, einen `BuildTask` im Projekt zu haben. Er erscheint automatisch
im Task-Dropdown, sobald er im Class-Manifest registriert ist. Runner und
Executor filtern sich selbst heraus, damit keine Endlosschleifen möglich sind.

Wenn deine Task eine eigene `cli_user_email`-Config verwendet, brauchst du
nichts weiter zu tun — der Executor propagiert seine E-Mail per
`Config::modify()->set($taskClass, 'cli_user_email', $email)` vor dem
`run()`-Aufruf.

### Frontend-Assets

- Vanilla-JS, kein Build-Step, kein Framework — liegt direkt in
  `client/dist/` und wird per `extra.expose` von Composer publiziert.
- Nach Änderungen an Assets: `composer vendor-expose` und ggf.
  Browser-Cache leeren (Silverstripe hängt kein `?m=…`-Query an).
- Assets werden über `LeftAndMain.extra_requirements_*` in `_config/config.yml`
  geladen. Reine Modul-Assets ohne Framework-JS-Abhängigkeit.

### SchedulerJobsField

Erweitert `GridField` nur, um `GridFieldDetailForm` für die Routen
`item/<ID>/edit` und `item/new` weiterzuverwenden; GridField-Markup wird
nicht gerendert. Das Template liefert nur einen Mount-Point mit der
Client-Konfiguration (URLs, Security-Token, Übersetzungen, Anfangszustand),
den Rest baut `SchedulerJobsField.js` auf.

Endpoints relativ zur Feld-URL (`admin/scheduler/EditForm/field/Jobs/…`):

| Route        | Methode | Zweck                                                  |
| ------------ | ------- | ------------------------------------------------------ |
| `state`      | GET     | Zustand aller Jobs (Polling).                          |
| `run/$ID`    | POST    | Job im detached Subprozess starten.                    |
| `sort`       | POST    | Neue Reihenfolge (`ids[]`); 409, solange ein Job läuft. |
| `delete/$ID` | POST    | Job löschen; 409, solange ein Job läuft.               |
| `enable/$ID` | POST    | Job wieder aktivieren, setzt den Fehlerzähler zurück.  |

Das Ergebnis jedes Laufs bucht `JobOutcomeService` genau einmal: der
Executor nach dem Lauf, der Runner nur, wenn der Executor abgestürzt oder
in den Timeout gelaufen ist, und die Stale-Detection für hängengebliebene
Läufe.

POST-Requests brauchen das Security-Token. Ein `RunningSince`-Lock gilt als
veraltet, wenn er älter als `MaxRuntimeSeconds` (bzw.
`JobRunnerService.default_subprocess_timeout`) plus 60 Sekunden ist — ein
abgestürzter Subprozess sperrt die Liste also nicht dauerhaft.

### CronScheduleField

- Wandelt Nutzereingaben in eine Standard-Cron-Expression
  (`*/15 * * * *`, `0 3 * * *`, …).
- Widget ist rein clientseitig; der PHP-Teil ist eine schlanke Ableitung
  von `TextField`, die die Assets lädt.
- Vor dem Speichern wird der String zusätzlich mit
  `Cron\CronExpression::isValidExpression()` validiert.
- Round-Trip-Parsing im JS unterstützt die 5 Presets — unbekannte
  Ausdrücke fallen auf den Advanced-Modus zurück (Direkteingabe).

### Feiertage

`GermanHolidays::isHoliday(\DateTimeInterface $d): bool` deckt die
9 bundesweit gesetzlichen Feiertage ab. Osterbezogene Termine kommen aus
der Gauß'schen Osterformel — keine `ext-calendar`-Extension nötig.
Landes- oder firmenspezifische Feiertage lassen sich per Extension oder
Subclass ergänzen.

### Detached-Subprozesse & Betriebssystem

Das `nohup … &`-Pattern funktioniert nur unter Unix (Linux, macOS, WSL,
DDEV-Container). Auf reinem Windows ohne WSL läuft der detached-Modus
**nicht** — dort bitte den synchronen `runDueJobs()` per Cron nutzen.

### Composer-Path-Repos & Class-Manifest

Wird das Modul während der Entwicklung per Path-Repo mit `symlink: true`
in ein Silverstripe-Projekt gemappt, entstehen unter Umständen
Class-Manifest-Duplikate (Silverstripe scannt sowohl den Projekt-Root als
auch `vendor/`). Abhilfe: das Modul im Root-`composer.json` als `replace`
deklarieren und das Path-Repo entfernen, sobald es unverändert ist.

### Übersetzungen

Alle CMS-Strings sind über `_t(__CLASS__ . '.KEY', 'Default')` in
`lang/de.yml` + `lang/en.yml` gepflegt. Beim Hinzufügen neuer Felder oder
Buttons unbedingt beide Sprachdateien synchron halten.

---

## Grenzen

- Kleinste Auflösung: das Intervall des Server-Crons (typisch 5 Min.).
- Langlaufende Jobs blockieren keine anderen, aber der Master-Runner
  wartet auf ihr Ende. Bei Jobs > Cron-Intervall bewusst
  `MaxRuntimeSeconds` setzen.
- Kein Multi-Node-Locking: wenn mehrere App-Server denselben Cron laufen
  lassen, muss auf einem File-Share oder DB-Lock zusätzlich synchronisiert
  werden.

## Lizenz

MIT
