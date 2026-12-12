When the process running a job dies
============================================================

What happens when the process running a job dies?
------------------------------------------------------------

A process can die while it runs a job: killed, out of memory, or stopped with its container during a deployment.
Nothing is left to end its job execution, which stays ``Running`` in the
:doc:`job execution storage </core-concepts/job-execution-storage>`: the user interface shows it as running,
and a query by status counts it as such.

The `FailStaleJobExecutionsJob <https://github.com/yokai-php/batch/tree/1.x/src/Job/FailStaleJobExecutionsJob.php>`__
finds these job executions, and marks them as failed:

* the job execution gets a failure, "The process executing this job has sent no sign of life since <date>",
  the ``Failed`` status, and an end time;
* so do its child job executions that are running, while those that are pending are marked as ``Abandoned``.

How does it know that a process is dead?
------------------------------------------------------------

A process that runs a job sends signs of life: each time the
`JobExecutionTicker <https://github.com/yokai-php/batch/tree/1.x/src/Job/JobExecutionTicker.php>`__
stores the progress of the job, it also records the date in ``JobExecution::$heartbeatAt``, on the root job execution.
The progress and the sign of life are stored together, at most once per interval of time,
5 seconds by default (see :ref:`how often the progress is stored <item-job-progress>`).
Until the ticker stores it for the first time, the start time of the job execution is its last sign of life.

A job execution that is still ``Running``, and silent for longer than the threshold of its job, is considered dead.
A job execution that is still running is never marked as failed, as long as its threshold is long enough:
it must be longer than the longest silence of the job, while it runs normally.

* An ``ItemJob`` calls the ticker after each batch: it is silent for the interval, plus the time of one batch.
* A ``JobWithChildJobs`` calls the ticker between two children, and each child sends its own signs of life,
  if it calls the ticker.
* A job of yours sends signs of life only if it calls the ticker, in its loop for instance,
  as in :doc:`how does a job show its progress while it runs? </core-concepts/job>`.
  A job that never calls it is silent from its start until its end: give it a threshold longer than its duration.
* A job that waits a long time in a single call, a long SQL query or a slow web service for instance,
  is silent meanwhile: give it a threshold longer than this call.

How do I set the threshold of a job?
------------------------------------------------------------

The job takes a default threshold, 1 hour unless you give another one,
and the threshold of some jobs, by job name.
A threshold is a relative duration, as understood by ``DateInterval::createFromDateString()``:
``"90 minutes"``, ``"3 hours"`` or ``"1 day"`` for instance.
A duration that goes back, or that cannot be subtracted from a date, as ``"2 weekdays"``, is refused.

.. literalinclude:: dead-process/fail-stale.php
   :language: php

The threshold of a job execution is the one of its child job execution that is running, if it has one,
or of its closest parent with a threshold, or the default one,
as for :ref:`the interval of the progress <item-job-progress>`:
a ``JobWithChildJobs`` that runs a slow child is given the threshold of this child.

With the Symfony bundle, configure the thresholds with the ``stale_executions`` key,
see :ref:`the configuration of the thresholds <symfony-stale-executions>`.

How do I run the detection?
------------------------------------------------------------

The ``FailStaleJobExecutionsJob`` is a job like any other: run it periodically, every few minutes for instance,
with a crontab, or with a :doc:`scheduler </core-concepts/scheduling>`.
Its summary tells how many job executions it ``checked``, those silent for longer than the shortest threshold,
and how many ``failed``. Each run is a job execution, kept in the storage.

With the Symfony bundle, the job is registered under the ``yokai_batch.fail_stale_job_executions`` name,
and the :doc:`yokai:batch:fail-stale command </bridges/symfony-console>` runs it.
With ``symfony/scheduler``, schedule it as any job:

.. literalinclude:: dead-process/symfony-scheduler.php
   :language: php

What if the process was alive after all?
------------------------------------------------------------

With a threshold too short, the job execution of a process that is still alive is marked as failed.
The next time this process stores the job execution, to record its progress for instance,
the storage refuses to store back as running a job execution that has ended:
it throws a ``JobExecutionAlreadyFinishedException``.
The job stops, releasing what it holds as after an error, and the job execution stored is left as it is:
``Failed``, with the failure that explains why.
The logs of the process say "Job execution has ended in another process, it is not stored".
The job execution in memory gets the ``JobExecutionAlreadyFinishedException`` as a failure, not stored,
so that the ``yokai:batch:run`` command, for instance, tells why it stopped.

A job that does not call the ticker until its end is not told: when it ends,
the ``JobExecutor`` stores its job execution, ended too, over the failed one,
``Completed`` for instance, and the failure is lost.

The same happens to a job execution stopped while a worker was starting it,
see :doc:`how do I stop a running job? </core-concepts/stopping-a-job>`.

Which storages can find these job executions?
------------------------------------------------------------

The job needs a ``QueryableJobExecutionStorageInterface``:
it queries the running job executions whose last sign of life is older than the shortest threshold,
with the ``heartbeat`` criterion of the ``QueryBuilder``,
then reads each of them again before failing it, as it may have progressed meanwhile.
The process may still end its job execution between this read and the write of the failed one:
with a ``ConditionalJobExecutionStorageInterface``, the job stores the failed job execution
only if the one stored is still running, in the same operation, and leaves it as it is otherwise.
With another storage, the failed job execution replaces the one that has just ended.

The ``FilesystemJobExecutionStorage``, the ``DoctrineDBALJobExecutionStorage``,
and the ``InMemoryJobExecutionStorage`` of your tests handle this criterion,
never store back as running a job execution that has ended,
and implement the ``ConditionalJobExecutionStorageInterface``:

* The DBAL storage keeps the sign of life in the ``heartbeat_at`` column.
  It updates the row of a running job execution only if the status stored is pending or running too,
  and the row of a failed one only if the status stored is running, in the same statement.
* The filesystem storage reads the file before writing it, while holding the lock of the job directory.

With the Symfony bundle, the job and the command are not registered when the storage cannot be queried.
To use the job with a storage of yours, handle the ``heartbeat`` criterion in its queries:
the heartbeat of the job execution, or its start time when it has none.
Call ``assertQueriesByHeartbeat($storage, $date)``, ``assertEndedExecutionsAreNotReopened($storage)``
and, if it implements the ``ConditionalJobExecutionStorageInterface``, ``assertStoresIfRunning($storage, $date)``,
from the ``Yokai\Batch\Test\Storage\JobExecutionStorageTestTrait``, in a test of your storage,
to check that it keeps this contract.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`How do I stop a running job? </core-concepts/stopping-a-job>`
