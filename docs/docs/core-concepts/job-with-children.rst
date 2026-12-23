Job with children
============================================================

One of the goals of this library is to allow reusability of code.
Whenever you build a ``Job``, you will ask yourself: "Am I doing this somewhere else?".
If the answer is "yes", you will be tempted to reuse the job entirely.

This is where ``JobWithChildJobs`` special job can be used.

.. literalinclude:: job-with-children/example.php
   :language: php

Between two children, the ``JobExecutionTicker`` stores the job execution if its interval has elapsed,
and it always stores it after the last child, by forcing a store,
see :ref:`how often the progress is stored <item-job-progress>`.
``JobWithChildJobs::withAnonymousChildren()`` builds a ticker with the default interval, on the storage it is given,
unless you give it yours as its last argument:
give it the ``JobExecutionTicker`` service with the Symfony bundle, to apply the intervals of your configuration.

Before each child, it checks whether a stop was requested: if so, or if a child was stopped,
the following children are not executed, and the job stops,
see :doc:`how to stop a running job </core-concepts/stopping-a-job>`.

.. note::
   As always in our job, this is only a way to achieve this goal.
   There are pros and cons, and you might consider alternatives.
   Depending on how you acquire the ``JobRegistry``, you might end up with the one with all jobs.
   This is not bad, but still, you are having access to all jobs, which can be dangerous in many ways.

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`


The hierarchy of JobExecution
------------------------------------------------------------

Whenever you use the ``JobWithChildJobs``, you will have to dive into ``JobExecution`` hierarchy.

When a job is started using the ``JobLauncherInterface``, a "root" ``JobExecution`` is created.
This object has an id, logs, and parameters.

But when a job is started in the ``JobWithChildJobs``, a "child" ``JobExecution`` is attached to the "root".
This "child" object behaves the same as the root, but:

* It does not have id on its own (it copies the id on the "root")
* It does not have logs on its own (all logs are merged at "root" level)
* It does not have parameters on its own (only "root" has)

.. note::
   The "child" ``JobExecution`` is not always attached to the "root", it can be attached to another "child".
   This occurs when you are nesting ``JobWithChildJobs``.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`What is a job execution storage? </core-concepts/job-execution-storage>`
