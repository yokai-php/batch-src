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

You should never have to call these methods yourself; the framework handles it internally.

.. _job-execution-logs:

What is in the logs of a job execution?
------------------------------------------------------------

The logs tell what happened, in short lines: they never repeat the details the job execution already keeps.
Besides what your own components log, the job execution logs:

* each failure, at the ``error`` level: its message only, the failure keeps the class and the trace of the exception;
* each warning, at the ``warning`` level: its message, followed by the index of the item when the warning is about
  a skipped item (``An error occurred on item 120.``); the warning keeps its context (the item, the exception…);
* each item skipped without a cause (``SkipItemException::justSkip()``), or with a context you provided,
  at the ``debug`` level: ``Skipping item 120.``, with your context, never with the item.

An item skipped with a cause and without a context is only mentioned by the warning its cause leaves,
when the context of this warning has the index of the item (see ``JobExecution::describeSkippedItem()``).
A cause of your own that leaves no warning leaves no line in the logs.

To read the details of failures and warnings, use ``JobExecution::getFailures()`` and ``JobExecution::getWarnings()``,
or the user interface of the :doc:`Symfony bundle </bridges/symfony-framework>`.

What implementations exist?
------------------------------------------------------------

**Built-in implementations:**

* `InMemoryJobExecutionLoggerFactory <https://github.com/yokai-php/batch/tree/1.x/src/Factory/JobExecutionLoggerFactory/InMemoryJobExecutionLoggerFactory.php>`__
  (default): keeps logs in memory during the execution.
  The logs themselves are the reference, so they are stored with the job execution by the job execution storage.
* `NullJobExecutionLoggerFactory <https://github.com/yokai-php/batch/tree/1.x/src/Factory/JobExecutionLoggerFactory/NullJobExecutionLoggerFactory.php>`__:
  discards all log messages.

**From bridges:**

* From ``monolog/monolog`` bridge:

  * `StreamJobExecutionLoggerFactory <https://github.com/yokai-php/batch-monolog/blob/1.x/src/StreamJobExecutionLoggerFactory.php>`__:
    writes one log file per job execution using Monolog's ``StreamHandler``.
    Logs survive the process and can be read back from the file.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`Bridge with Monolog </bridges/monolog>`
   | :doc:`Bridge with Symfony Framework </bridges/symfony-framework>`
