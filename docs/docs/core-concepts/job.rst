Job
============================================================

What is a job?
------------------------------------------------------------

A job is the class that is responsible for **what** your code is doing.

This is the class you will have to create (or reuse), as it contains the
business logic required for what you wish to achieve.

How to create a job?
------------------------------------------------------------

.. literalinclude:: job/do-stuff-job.php
   :language: php

The only requirement is implementing
`JobInterface <https://github.com/yokai-php/batch/tree/1.x/src/Job/JobInterface.php>`__.

How does a job show its progress while it runs?
------------------------------------------------------------

The job execution is stored when the job starts, and when it ends.
A job that runs for a while can store it in between, so that its progress, its summary for instance, can be followed.
Instead of the storage, inject the ``JobExecutionTicker``, and call its ``tick()`` method each time the job progressed:
it stores the job execution at most once per interval of time, 5 seconds by default,
see :ref:`how often the progress is stored <item-job-progress>`.

.. literalinclude:: job/progress-job.php
   :language: php

Call ``tick($jobExecution, force: true)`` to store the job execution anyway, when the job reached a step that must be
visible.
``force`` means "store whatever the time elapsed since the last store", it does not mean that the job ends:
a job can force a store at any step.

Each call to ``tick()`` is also a point where the job can be stopped, if a stop was requested:
see :doc:`how to stop a running job </core-concepts/stopping-a-job>`.
Each time it stores the job execution, the ticker also records a sign of life of the process:
a job that stays silent for longer than its threshold is considered dead, and marked as failed,
see :doc:`what happens when the process running a job dies </core-concepts/dead-process>`.

What types of job exist?
------------------------------------------------------------

**Built-in jobs:**

* `AbstractDecoratedJob <https://github.com/yokai-php/batch/tree/1.x/src/Job/AbstractDecoratedJob.php>`__: a job
  that is designed to be extended, helps job construction.
* `FailStaleJobExecutionsJob <https://github.com/yokai-php/batch/tree/1.x/src/Job/FailStaleJobExecutionsJob.php>`__:
  a job that marks as failed the job executions left running by a process that died
  (:doc:`documentation </core-concepts/dead-process>`).
* `ItemJob <https://github.com/yokai-php/batch/tree/1.x/src/Job/Item/ItemJob.php>`__: ETL like, batch processing
  job (:doc:`documentation </core-concepts/item-job>`).
* `JobWithChildJobs <https://github.com/yokai-php/batch/tree/1.x/src/Job/JobWithChildJobs.php>`__: a job that
  trigger other jobs (:doc:`documentation </core-concepts/job-with-children>`).
* `TriggerScheduledJobsJob <https://github.com/yokai-php/batch/tree/1.x/src/Trigger/TriggerScheduledJobsJob.php>`__:
  a job that trigger other jobs when schedule is due (:doc:`documentation </core-concepts/scheduling>`).

**Jobs from bridges:**

* From ``league/flysystem`` bridge:

  * `CopyFilesJob <https://github.com/yokai-php/batch-league-flysystem/blob/1.x/src/Job/CopyFilesJob.php>`__:
    copy files from one filesystem to another.
  * `DeleteFilesJob <https://github.com/yokai-php/batch-league-flysystem/blob/1.x/src/Job/DeleteFilesJob.php>`__:
    delete files from a filesystem.
  * `MoveFilesJob <https://github.com/yokai-php/batch-league-flysystem/blob/1.x/src/Job/MoveFilesJob.php>`__:
    move files from one filesystem to another.

.. seealso::
   | :doc:`How do I start a job? </core-concepts/job-launcher>`
   | :doc:`How do I build a batch processing job? </core-concepts/item-job>`
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`
