Stopping a job execution
============================================================

How do I stop a running job?
------------------------------------------------------------

Give the job execution to the
`JobExecutionStopper <https://github.com/yokai-php/batch/tree/1.x/src/Job/JobExecutionStopper.php>`__:

.. literalinclude:: stopping-a-job/stop.php
   :language: php

The job may run in another process, a Messenger worker or a command, even on another machine:
the stopper records a stop request in the :doc:`job execution storage </core-concepts/job-execution-storage>`,
and the process that runs the job reads it there.

With the Symfony bundle, the stopper is the ``Yokai\Batch\Job\JobExecutionStopper`` service.
You can also stop a job execution from the command line, with the
:doc:`yokai:batch:stop command </bridges/symfony-console>`,
and from the :doc:`user interface </bridges/symfony-framework>`, with the "Stop" button of a job execution.

What happens to the job execution?
------------------------------------------------------------

It depends on its status:

* ``Pending``: it has not started yet, it is stopped at once.
  Its status is ``Stopped``, its end time is now, and a worker that receives it later does not execute it.
  The storage decides from the job execution it has stored, not from the copy given to the stopper:
  if a worker has started it since the copy was read, it is requested to stop, as a running one,
  and the worker does not execute its job.
* ``Running``: the stop is requested, and the job stops at its next safe point.
  Its job execution then ends with the ``Stopped`` status, without failure,
  and its logs say "Job stopped on request".
* Any other status: it has already ended, the stopper throws a ``CannotStopJobExecutionException``.

A stop is requested for the root job execution:
stopping a child job execution stops its root, and with it every child that has not ended.
While the job runs, the user interface shows when the stop was requested.

The ``Stopped`` status wins over ``Completed``: a job execution that was stopped is not completed,
even when its job ends normally afterwards.
``Failed`` wins over every other status.

.. warning::
   A job execution whose process was killed stays ``Running``:
   requesting it to stop changes nothing, as no process will read the request.
   It is marked as failed once silent for long enough, see :doc:`/core-concepts/dead-process`.

Where does a job stop?
------------------------------------------------------------

A job stops only where it is safe to: at the points where it calls the
`JobExecutionTicker <https://github.com/yokai-php/batch/tree/1.x/src/Job/JobExecutionTicker.php>`__.
Each time it stores the job execution, the ticker also checks whether a stop was requested,
and if so, it throws a ``JobExecutionStoppedException``, that the job lets through.

* An ``ItemJob`` stops between two batches: after the batch during which the ticker learns the request.
  The items of this batch are written, and so are all the items expanded from the last item read
  (an item is never half written).
  Its components are then terminated with the ``Stopped`` status, see
  :doc:`what a component does when the job ends </core-concepts/item-job/custom-components>`.
* An ``ItemJob`` that is writing its last batch completes: every item was written.
  It cannot know that its reader has no more items until it asks for the next one, though:
  a request received while it writes a full batch, which happens to be the last one, stops it.
* A ``JobWithChildJobs`` checks the request before each child, whatever the interval.
  When a child is stopped, or when the request is received between two children,
  the following children are not executed and marked as ``Abandoned``, and the job stops.
  A request received while the last child runs, which ends without checking it, does not stop the job.
* A job of yours stops where it calls the ticker:

.. literalinclude:: stopping-a-job/stoppable-job.php
   :language: php

When your job has nothing left to do, call ``tick($jobExecution, force: true, stoppable: false)``:
it stores the job execution, whatever the interval, and never stops the job, as it did all its work.

A job that never calls the ticker runs until its end, as does a job whose storage does not keep the requests.

How long does it take for a job to stop?
------------------------------------------------------------

The ticker checks the request each time it stores the job execution,
so at most once per interval of time, 5 seconds by default (see :ref:`how often the progress is stored <item-job-progress>`).
An ``ItemJob`` stops within one interval, plus the time of one batch, after the request:
a long interval, or a batch that lasts long, delays the stop as much.

Which storages can stop a job?
------------------------------------------------------------

Those implementing
`StoppableJobExecutionStorageInterface <https://github.com/yokai-php/batch/tree/1.x/src/Storage/StoppableJobExecutionStorageInterface.php>`__:
the ``FilesystemJobExecutionStorage``, the ``DoctrineDBALJobExecutionStorage``,
and the ``InMemoryJobExecutionStorage`` of your tests.
They keep the request apart from the rest of the job execution:
the process that runs the job keeps storing the job execution it has in memory, and must not remove the request.

* The DBAL storage keeps it in the ``stop_requested_at`` column, that storing a job execution never writes.
* The filesystem storage keeps it in the file of the job execution, and reads the file before writing it.
  It reads and writes while holding a lock (``flock``) on a ``.lock`` file of the job directory,
  so that two processes never write over each other.
  On a filesystem without locks, some network filesystems for instance, two processes that write the file
  at the same moment can lose what the first one wrote: the request, or the end of the job.
  A network filesystem can also show the request a few seconds late.

The filesystem storage writes a file aside, then renames it: a process never reads a file that is half written.
The file then belongs to the last process that wrote it, and every process that stores job executions,
a web server and a worker for instance, needs the right to write in the directory,
which must not have the sticky bit when they run as different users.
A process killed while it writes leaves a ``<id>.json.<random>.tmp`` file, that you can remove.

With any other storage, a job cannot be stopped: the user interface has no "Stop" button,
and the command tells that the storage does not support it.
To stop a job with a storage of yours, implement ``StoppableJobExecutionStorageInterface``:
its ``requestStop()`` decides from the status stored, in one operation,
and stops at once a job execution that is still pending.
Call ``assertStopRequests($storage, $requestedAt)``, from the ``Yokai\Batch\Test\Storage\JobExecutionStorageTestTrait``,
in a test of your storage, to check that it keeps this contract.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`What is a job with children? </core-concepts/job-with-children>`
