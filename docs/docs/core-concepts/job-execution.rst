Job execution
============================================================

What is a Job execution?
------------------------------------------------------------

A `JobExecution <https://github.com/yokai-php/batch/tree/1.x/src/JobExecution.php>`__ is the class that holds
information about one execution of a :doc:`job </core-concepts/job>`.

What kind of information does it hold?
------------------------------------------------------------

* ``JobExecution::$jobName``: The Job name (job id)
* ``JobExecution::$id``: The execution id
* ``JobExecution::$parameters``: Some parameters with which job was executed
* ``JobExecution::$status``: A status (pending, running, stopped, completed, abandoned, failed)
* ``JobExecution::$launchedAt``: The date and time when the job was launched
* ``JobExecution::$startTime``: Start time
* ``JobExecution::$endTime``: End time
* ``JobExecution::$stopRequestedAt``: The date and time when a stop was requested, see :doc:`/core-concepts/stopping-a-job`
* ``JobExecution::$heartbeatAt``: The last sign of life of the process that runs the job, see :doc:`/core-concepts/dead-process`
* ``JobExecution::$failures``: A list of failures (usually exceptions)
* ``JobExecution::$warnings``: A list of warnings (usually skipped items), bounded by a :doc:`warning policy </core-concepts/warning-policy>`
* ``JobExecution::$summary``: A summary (can contain any data you wish to store)
* ``JobExecution::$logger``: The associated logger
* ``JobExecution::$childExecutions``: Some child execution

The dates come from a :doc:`clock </core-concepts/clock>`.
``JobExecution::getDuration()`` returns the time between the start and the end, or ``null`` until the job execution has ended.

.. seealso::
   | :doc:`How is a job execution created? </core-concepts/job-launcher>`
   | :doc:`How can I retrieve a job execution afterwards? </core-concepts/job-execution-storage>`
   | :doc:`How are job execution logs stored? </core-concepts/job-execution-logger>`
   | :doc:`Where do the dates come from? </core-concepts/clock>`
   | :doc:`How many warnings are kept? </core-concepts/warning-policy>`
   | :doc:`How do I stop a running job? </core-concepts/stopping-a-job>`
   | :doc:`What happens when the process running a job dies? </core-concepts/dead-process>`
