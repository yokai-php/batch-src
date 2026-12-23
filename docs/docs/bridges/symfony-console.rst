Bridge with ``symfony/console``
============================================================

Refer to the `official documentation <https://symfony.com/doc/current/console.html>`__ on Symfony's website.

This bridge provides ways to interact with the library within a CLI command.


Launch Job command
------------------------------------------------------------

The `RunJobCommand <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/RunJobCommand.php>`__
can execute any job.

The command accepts 2 arguments:

* the job name to execute
* the job parameters for the ``JobExecution`` (optional)

Examples:

.. code-block:: console

    bin/console yokai:batch:run import
    bin/console yokai:batch:run export '{"toFile":"/path/to/file.xml"}'

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`


Launch job with an asynchronous command
------------------------------------------------------------

The `RunCommandJobLauncher <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/RunCommandJobLauncher.php>`__
executes jobs via an asynchronous Symfony command.

The command called is ``yokai:batch:run``, and the command will actually execute the job.

Additionally, the command will run with an output redirect (``>>``) to ``var/log/batch_execute.log``.

.. seealso::
   | :doc:`What is a job launcher? </core-concepts/job-launcher>`


Setup JobExecution storage command
------------------------------------------------------------

The `SetupStorageCommand <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/SetupStorageCommand.php>`__
can prepare required infrastructure for the configured ``JobExecution`` storage.

Usage:

.. code-block:: console

    bin/console yokai:batch:setup-storage

.. seealso::
   | :doc:`What is a job execution storage? </core-concepts/job-execution-storage>`


Fail stale job executions command
------------------------------------------------------------

The `FailStaleJobExecutionsCommand <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/FailStaleJobExecutionsCommand.php>`__
marks as failed the job executions left running by a process that died:
those that are still running, and whose process has sent no sign of life for longer than the threshold of their job.
It executes the ``FailStaleJobExecutionsJob``, registered under the ``yokai_batch.fail_stale_job_executions`` name,
and tells how many job executions it checked, and how many it marked as failed.

Usage, every few minutes, from a crontab for instance:

.. code-block:: console

    bin/console yokai:batch:fail-stale

It is not registered when the job execution storage cannot be queried.

.. seealso::
   | :doc:`What happens when the process running a job dies? </core-concepts/dead-process>`


Stop job command
------------------------------------------------------------

The `StopJobCommand <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/StopJobCommand.php>`__
stops a job execution that has not started yet, or requests a job execution that is running to stop.

The command accepts 2 arguments:

* the job name
* the job execution id

Example:

.. code-block:: console

    bin/console yokai:batch:stop import 6e2b4c5d8a1f3

It fails when the job execution cannot be found, when it has already ended,
or when the storage does not support stopping a job execution.

.. seealso::
   | :doc:`How do I stop a running job? </core-concepts/stopping-a-job>`
