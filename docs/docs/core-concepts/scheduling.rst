How do I launch jobs on a schedule or on a condition?
============================================================

The library does not run in the background: nothing happens until you launch a job.
To launch jobs according to a calendar, or when a condition is met,
you use a job that launches the other ones: the
`TriggerScheduledJobsJob <https://github.com/yokai-php/batch/blob/1.x/src/Trigger/TriggerScheduledJobsJob.php>`__.

If your project uses ``symfony/messenger``, a calendar can also be handled by
:ref:`symfony/scheduler <scheduling-symfony-scheduler>`.

How does it work?
------------------------------------------------------------

``TriggerScheduledJobsJob`` is a job like any other.
It is built with a list of
`SchedulerInterface <https://github.com/yokai-php/batch/blob/1.x/src/Trigger/Scheduler/SchedulerInterface.php>`__
and a :doc:`job launcher </core-concepts/job-launcher>`.

Each time it is executed, it does the following:

#. It asks each scheduler, in the order you provided them, which jobs are due.
   Each scheduler receives the job execution of the trigger job, and returns
   `ScheduledJob <https://github.com/yokai-php/batch/blob/1.x/src/Trigger/Scheduler/ScheduledJob.php>`__
   objects: a job name, optional parameters and an optional job execution id.
#. It launches each scheduled job right away, with the job launcher you provided.
   The parameters of the scheduled job are sent to the launcher.
   If the scheduled job has an id, it is added to these parameters as ``_id``.
   Without an id, the launcher generates one.
#. It adds an info log ``Launched scheduled job.`` to its own job execution for each launched job,
   with the scheduler class, the job name and the job execution id.
#. At the end, it sets the ``jobs`` entry of its own summary: the same list of scheduler class, job name and id.

Nothing else is left on the job execution of the trigger.
The job executions of the scheduled jobs are independent, and found in the
:doc:`job execution storage </core-concepts/job-execution-storage>`, under the ids listed in the summary.

What happens when a scheduled job fails?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Nothing happens to the trigger.
The failure of a scheduled job is recorded on its own job execution, the trigger goes on with the next one.

The trigger fails only if something throws within it:
a scheduler or the job launcher.
In this case, the remaining schedulers are not asked, the job execution of the trigger is marked as failed,
and its summary has no ``jobs`` entry, even if some jobs were launched before the exception
(they are still in the logs of the trigger).

What happens when two executions of the trigger overlap?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Nothing prevents it, and the trigger does not remember what it launched before.
Each execution asks the schedulers again, and launches everything that is due.
The schedulers provided with the library do not remember anything either,
so a job that is due stays due until you change something.
It is up to you to make sure a scheduled job is not launched twice:

* **Give a job execution id to the scheduled job.**
  What happens next depends on the launcher.
  The ``SimpleJobLauncher`` finds the job execution with this id in the storage, and only executes it if it is still pending:
  a job that was already started, or finished, is not executed again.
  The ``RunCommandJobLauncher`` creates a new job execution with this id on each launch, and runs the command:
  the id does not protect you with this launcher.
* **Make the job change what made it due**: for instance, a job launched because a file exists should move the file.

The same applies when the launcher is synchronous (it is the case of the ``SimpleJobLauncher``):
the scheduled jobs are executed one after the other inside the trigger,
so the longer they take, the more likely the next execution of the trigger overlaps with this one.

How do I launch the trigger regularly?
------------------------------------------------------------

The trigger is a job like any other: you have to launch it yourself, as often as you want your conditions evaluated.
For instance, using a crontab and the ``yokai:batch:run`` command of the
:doc:`symfony/console bridge </bridges/symfony-console>`
(`RunJobCommand <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/RunJobCommand.php>`__):

.. code-block:: text

    * * * * * cd /path/to/project && php bin/console yokai:batch:run trigger-scheduled-jobs

You can use any other tool that is able to run a command, or a ``JobLauncherInterface`` periodically,
such as :ref:`symfony/scheduler <scheduling-symfony-scheduler>`.

.. note::
   The command runs the trigger in its own process, but the scheduled jobs are launched
   by the job launcher you provided to the trigger.
   With a ``SimpleJobLauncher``, they run in the process of the command.
   With a ``RunCommandJobLauncher`` or a ``DispatchMessageJobLauncher``, they are only queued.

.. _scheduling-symfony-scheduler:

How do I use ``symfony/scheduler``?
------------------------------------------------------------

`symfony/scheduler <https://symfony.com/doc/current/scheduler.html>`__ is built on top of ``symfony/messenger``:
it dispatches the messages you register, at the dates you ask for.
The :doc:`symfony/messenger bridge </bridges/symfony-messenger>` already provides the message that launches a job,
the ``LaunchJobMessage``, and the handler that answers it.
So the only thing to write is a schedule that dispatches this message.
There is no code specific to ``symfony/scheduler`` in the library.

Each message makes the job run with its own job execution,
exactly as if you launched it with a :doc:`job launcher </core-concepts/job-launcher>`.

To launch a job according to the calendar
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Register a ``RecurringMessage`` that dispatches a ``LaunchJobMessage`` for each job:

.. literalinclude:: scheduling/symfony-scheduler-cron.php
   :language: php

Then run a worker that consumes the transport of the schedule.
The transport is named after the schedule, here ``scheduler_batch``:

.. code-block:: text

    php bin/console messenger:consume scheduler_batch

The jobs are executed by the handler of the message, in the process of the worker, unless you routed
the ``LaunchJobMessage`` to another transport, as explained in the
:doc:`symfony/messenger bridge </bridges/symfony-messenger>`.

To launch a job when a condition is met
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The triggers of ``symfony/scheduler`` only compute dates: they cannot tell whether a condition is met.
This is why a file, a flag or a database row cannot be watched by a custom trigger:
a trigger returning ``null`` is never asked again.
For conditions, keep the schedulers of this page, and let ``symfony/scheduler`` launch
the ``TriggerScheduledJobsJob`` regularly:

.. literalinclude:: scheduling/symfony-scheduler-trigger.php
   :language: php

Why not plug the schedulers of this page directly in the schedule of ``symfony/scheduler``?
It is possible to write the glue (a message provider that asks a scheduler what is due, and returns no message when nothing is),
but the library does not provide it, because the trigger job already does it better:

* A scheduler needs the job execution of the trigger.
  Outside of the trigger job, there is none, so it would have to be a throwaway one.
* The failures and the logs of a scheduler are written on the job execution of the trigger,
  for instance when the ``FileFoundScheduler`` cannot tell whether the file exists.
  Written on a throwaway job execution, they would be lost.
* Each evaluation of the conditions is a job execution, in the
  :doc:`job execution storage </core-concepts/job-execution-storage>`:
  you can see when the conditions were evaluated, and what was launched.

.. note::
   The ``symfony/scheduler`` and the schedulers of this page are two different things that share a name.
   The first one decides *when*, the second ones decide *what is due*.
   Use the first alone for a calendar, the second ones (launched by whatever you prefer) for conditions,
   and a crontab if your project does not use ``symfony/messenger``.

What schedulers are provided?
------------------------------------------------------------

The first two schedulers take a list of entries.
An entry is the condition that makes the job due, followed by the arguments of a ``ScheduledJob``:
the job name, the parameters and the job execution id.
The last two can be ``null``, or left out when your static analysis tool allows it.

TimeScheduler
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Use the
`TimeScheduler <https://github.com/yokai-php/batch/blob/1.x/src/Trigger/Scheduler/TimeScheduler.php>`__
to launch a job once a date has passed.
An entry is due when its date is before (or equal to) the start time of the trigger job execution.

.. literalinclude:: scheduling/time-scheduler.php
   :language: php

.. warning::
   There is no "once" here: after its date, an entry is due on every execution of the trigger.
   Give it a job execution id, or have your job protect itself against being launched again.

CallbackScheduler
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Use the
`CallbackScheduler <https://github.com/yokai-php/batch/blob/1.x/src/Trigger/Scheduler/CallbackScheduler.php>`__
to launch a job when a condition you wrote is met.
The first element of an entry is a callable that receives the job execution of the trigger.
When it returns a truthy value, the entry is due.

.. literalinclude:: scheduling/callback-scheduler.php
   :language: php

FileFoundScheduler
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Use the
`FileFoundScheduler <https://github.com/yokai-php/batch-league-flysystem/blob/1.x/src/Scheduler/FileFoundScheduler.php>`__
of the :doc:`league/flysystem bridge </bridges/league-flysystem>`
to launch a job when a file exists on a filesystem.

It only has one job, so it is not built with a list of entries, but with:

* the filesystem to look at;
* a :doc:`job parameter accessor </core-concepts/job-parameter-accessor>` returning the location, as a string;
* the name of the job to launch;
* optionally, the parameters of the job, and the job execution id: each can be given directly,
  or computed by a closure that receives the job execution of the trigger.

.. literalinclude:: scheduling/file-found-scheduler.php
   :language: php

The scheduler does not touch the file.
As long as it exists, the job is launched on every execution of the trigger:
the launched job is the one that should move or delete the file.

If the location is not a string, the scheduler throws an exception, and the trigger fails.
If the filesystem cannot tell whether the file exists, no job is launched,
an error is logged, and a failure is added to the job execution of the trigger.
This failure does not change its status: the trigger is still marked as completed.

How do I write my own scheduler?
------------------------------------------------------------

Implement
`SchedulerInterface <https://github.com/yokai-php/batch/blob/1.x/src/Trigger/Scheduler/SchedulerInterface.php>`__:
its ``get()`` method receives the job execution of the trigger, and returns the
``ScheduledJob`` objects that are due now, or nothing.
Any ``iterable`` is accepted, so a generator works too.

.. literalinclude:: scheduling/custom-scheduler.php
   :language: php

``ScheduledJob`` is built with the job name, then the parameters (empty by default), then the job execution id (none by default).
The scheduler above gives an id that is the same all day long:
with a ``SimpleJobLauncher``, the report is launched once a day, even if the trigger is executed every minute.

How do I declare the trigger in a Symfony project?
------------------------------------------------------------

The trigger must be registered as a job, like :doc:`any other </best-practices/naming-jobs>`.
It is final, so decorate it in a job class of your project (extending ``AbstractDecoratedJob``),
where you build the schedulers.
The default job launcher is autowired.

.. literalinclude:: scheduling/symfony-job.php
   :language: php

You can then launch the job named ``trigger-scheduled-jobs``, as in the crontab above.

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`
   | :doc:`How do I launch a job? </core-concepts/job-launcher>`
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`
