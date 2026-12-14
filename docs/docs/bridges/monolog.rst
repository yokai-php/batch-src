Bridge with ``monolog/monolog``
============================================================

Refer to the `official documentation <https://seldaek.github.io/monolog/>`__ on Monolog's website.

This bridge provides file-based log storage for job executions using Monolog's ``StreamHandler``.
The core library already writes job execution logs to files, without Monolog
(see :doc:`job execution logger </core-concepts/job-execution-logger>`):
use this bridge when you need Monolog processors or formatters.


Store job execution logs in files
------------------------------------------------------------

The
`StreamJobExecutionLoggerFactory <https://github.com/yokai-php/batch-monolog/blob/1.x/src/StreamJobExecutionLoggerFactory.php>`__
creates one log file per job execution, named after the job execution id, in a ``LogDirectory``.
Logs written during execution are readable afterwards via the same reference.
Log files are named, read and deleted like the ones of the ``FileJobExecutionLoggerFactory`` of the core library:
switching from one factory to the other keeps logs readable.
It gives Monolog the :doc:`clock </core-concepts/clock>` that dates the log records.

.. warning::
   The directory must be shared by every process that launches, executes or displays job executions.
   Otherwise, logs of executions which ran elsewhere are read as empty.

.. note::
   A job execution whose logs were stored by another logger (the in-memory one, for instance)
   is restored with an in-memory logger, so its logs remain readable.
   This happens with job executions stored before switching to this factory.

.. literalinclude:: monolog/stream-logger-factory.php
   :language: php

.. seealso::
   | :doc:`What is a job execution logger? </core-concepts/job-execution-logger>`
   | :doc:`Bridge with Symfony Framework </bridges/symfony-framework>`


Organize log files in subdirectories
------------------------------------------------------------

By default, all log files land in the same directory.
For large workloads this can become a filesystem performance issue.
You can configure the ``LogDirectory`` to spread files across nested subdirectories,
named after a hash of the job execution id, so files are spread evenly whatever the id generator:

.. literalinclude:: monolog/stream-logger-factory-with-subdirectories.php
   :language: php


Delete log files
------------------------------------------------------------

When a job execution is removed from the :doc:`storage </core-concepts/job-execution-storage>`, its log file is deleted.

* A log file that does not exist (anymore) is not an error.
* A log file that cannot be deleted (the user of the process is not allowed to, for instance)
  makes the removal fail, and the job execution stays.
* Subdirectories are never deleted, even when empty: another log file may be created in them at the same time.

.. note::
   The reference of the logs is the path of the file, relative to the directory.
   A reference that could designate a file outside the directory (an absolute path, a ``..`` segment)
   is never read nor deleted: it is read as in-memory logs.
   A job execution id that could designate another file (``../x``, for instance) is encoded to name the file.


Customize the Monolog stack
------------------------------------------------------------

You can provide Monolog processors and a custom formatter to control how records are written.
Processors are applied to every log record before it is written.
The formatter controls the final string representation written to the file.

.. literalinclude:: monolog/stream-logger-factory-with-processors.php
   :language: php
