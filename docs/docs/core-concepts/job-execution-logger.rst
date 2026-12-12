Job execution logger
============================================================

What is a job execution logger?
------------------------------------------------------------

Every ``JobExecution`` carries a
`JobExecutionLoggerInterface <https://github.com/yokai-php/batch/tree/1.x/src/Logger/JobExecutionLoggerInterface.php>`__
instance that records log messages produced during the execution.

It extends PSR-3's ``LoggerInterface``, so anything you can do with a standard logger
(``info``, ``warning``, ``error``, etc.) works here.
On top of that, it exposes two extra methods to read the logs back:

* ``getLogs(): iterable<string>`` — streams log lines lazily, suitable for large files or HTTP streaming
* ``getLogsContent(): string`` — returns the full log content as a string (loads everything in memory)

It also exposes ``getReference(): string``, a string serialized alongside the ``JobExecution``
that allows the log storage to be restored after the execution is loaded back from storage.

How are loggers created and restored?
------------------------------------------------------------

The
`JobExecutionLoggerFactoryInterface <https://github.com/yokai-php/batch/tree/1.x/src/Factory/JobExecutionLoggerFactoryInterface.php>`__
is responsible for the full lifecycle:

* ``create(string $jobExecutionId)`` — called when a new ``JobExecution`` is created.
  Returns a fresh logger ready to receive messages.
* ``restore(string $logsReference)`` — called when a ``JobExecution`` is loaded from storage.
  Reconstructs the logger from the reference that was serialized with the execution.
* ``delete(string $logsReference)`` — called when a ``JobExecution`` is removed from storage.
  Deletes the logs designated by the reference.

You should never have to call these methods yourself; the framework handles it internally.

How are logs deleted?
------------------------------------------------------------

When a :doc:`job execution storage </core-concepts/job-execution-storage>` removes a job execution
(``remove()``, or ``purge()`` for many), it asks the factory to delete the logs first, then removes the job execution.

* Logs that do not exist (anymore) are not an error: the job execution is removed.
* Logs that exist but cannot be deleted (a file the process is not allowed to delete, for instance)
  make the removal fail with an exception, and the job execution stays.
  Fix the cause, then remove the job execution again.
* Child job executions share the logs of their root job execution: only the root one deletes them.

If you write your own factory, ``delete()`` must follow the same rules:
do nothing for logs that are already gone, ignore a reference that designates no logs of your factory,
and throw a ``Yokai\Batch\Exception\CannotDeleteLogsException`` when logs exist but cannot be deleted.
Keep references short (at most 255 characters):
the Doctrine DBAL storage takes longer values for logs contents, and does not ask to delete them when purging.

What implementations exist?
------------------------------------------------------------

**Built-in implementations:**

* `FileJobExecutionLoggerFactory <https://github.com/yokai-php/batch/tree/1.x/src/Factory/JobExecutionLoggerFactory/FileJobExecutionLoggerFactory.php>`__
  (default of the Symfony bundle): writes one log file per job execution, see below.
  The reference is the path of the file, relative to the directory.
* `InMemoryJobExecutionLoggerFactory <https://github.com/yokai-php/batch/tree/1.x/src/Factory/JobExecutionLoggerFactory/InMemoryJobExecutionLoggerFactory.php>`__:
  keeps logs in memory during the execution.
  The logs themselves are the reference, so they are stored with the job execution by the job execution storage,
  and removed with it.
* `NullJobExecutionLoggerFactory <https://github.com/yokai-php/batch/tree/1.x/src/Factory/JobExecutionLoggerFactory/NullJobExecutionLoggerFactory.php>`__:
  discards all log messages.

**From bridges:**

* From ``monolog/monolog`` bridge:

  * `StreamJobExecutionLoggerFactory <https://github.com/yokai-php/batch-monolog/blob/1.x/src/StreamJobExecutionLoggerFactory.php>`__:
    writes one log file per job execution using Monolog's ``StreamHandler``,
    with Monolog processors and formatter.
    Its log files are named, read and deleted like the ones of the file logger factory:
    switching from one to the other keeps logs readable.

Which one to choose?
------------------------------------------------------------

* **file**: the default choice. Logs are written to the disk as they come, and read back line by line:
  their size does not matter, and they are kept even if the process is killed.
* **memory**: when the processes share nothing but the job execution storage (several servers, ephemeral containers),
  and jobs log little. Logs are held in memory for the whole job, and stored with the job execution after each batch:
  the larger they get, the more each write costs.
* **null**: when the logs of job executions are of no use.
* **stream**: like **file**, when you need Monolog processors or formatters.

Store logs in files
------------------------------------------------------------

The file logger factory writes the logs of each job execution in its own file,
in a ``LogDirectory``, named after the job execution id (``{id}.log``).
An id that could designate another file (``../x``, for instance) is encoded;
usual ids (uniqid, UUID, ULID) are left unchanged.
A line is written like ``[2026-12-12 13:14:15] INFO: Job started {"job":"import"}``, dated by the
:doc:`clock </core-concepts/clock>`; a message on several lines is written on one line.

.. literalinclude:: job-execution-logger/file-logger-factory.php
   :language: php

* The directory of the file is created with the logger, when the job is launched:
  if it cannot be created or written, the launch fails.
  The launch fails too if the job execution id is too long to name a file (more than 255 bytes once encoded).
* The file is created with the first line, and every line is written immediately.
  If the directory is missing then (on a worker which did not launch the job, for instance), it is created again.
* Writing a line never makes the job fail: if the disk is full for instance,
  the first line that cannot be written triggers a PHP warning, and the lines are lost.
  If an error handler turns the warning into an exception (Symfony in debug mode), the message goes to the error log of PHP.
* A job execution stored with in-memory logs (before switching to this factory, for instance)
  is restored with an in-memory logger: its logs remain readable.

.. warning::
   Log files are on the local filesystem:

   * The directory must be writable by every process that launches or executes job executions,
     and readable by every process that displays them.
     With several servers or containers, it must be a shared volume:
     otherwise, the logs of job executions which ran elsewhere cannot be read.
     Writing concurrently to the same file is not guaranteed on network filesystems (NFS).
   * Processes running as different users (a worker as ``root``, the web server as ``www-data``)
     can read the files of each other, but may not be allowed to delete them: use the same user, or a common group.
   * Nothing rotates the files: they are deleted with their job executions.
     Do not let an external tool (``logrotate``, a cleanup of ``var/log``) remove or truncate them:
     their job executions would have no logs anymore.
   * A log file stays open until its logger is destroyed.
     A job execution with children forms a reference cycle with them (they share the logger of their parent),
     so PHP only destroys it, and closes its log file, when it collects cycles.
     A long running process executing many jobs with children (a Messenger worker, for instance)
     may keep many files open: call ``gc_collect_cycles()`` after each job execution if it reaches the limit of open files.
   * Only the reference is serialized with the job execution:
     a job execution exported to another server does not take its logs along.
   * The in-memory logger does not read log files: a job execution logged to a file, then read with the in-memory
     logger factory, shows the path of its log file as logs, and its log file is not deleted with it.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`Bridge with Monolog </bridges/monolog>`
   | :doc:`Bridge with Symfony Framework </bridges/symfony-framework>`
