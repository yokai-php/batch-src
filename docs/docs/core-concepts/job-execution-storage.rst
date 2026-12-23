Job execution storage
============================================================

What is a job execution storage?
------------------------------------------------------------

Whenever a job is launched, whether it starts immediately or not, an
execution is stored for it.

The executions are stored to allow you to keep an eye on what is
happening.

This persistence is the responsibility of the job execution storage.

How do I store my Job Execution?
------------------------------------------------------------

You should never be forced to store ``JobExecution`` yourself.

This is the role of the :doc:`JobLauncher </core-concepts/job-launcher>` to store it whenever
it is required (usually at the beginning and the end of the job
execution).

How can I retrieve a Job Execution afterwards?
------------------------------------------------------------

Every storage implements
`JobExecutionStorageInterface <https://github.com/yokai-php/batch/tree/1.x/src/Storage/JobExecutionStorageInterface.php>`__
that has a method called ``retrieve``. Use this method to retrieve one
execution using job name and execution id.

Depending on which storage you decided to use, you may also be able to:

* list all executions for a particular job, if your storage implements
  `ListableJobExecutionStorageInterface <https://github.com/yokai-php/batch/tree/1.x/src/Storage/ListableJobExecutionStorageInterface.php>`__;
* filter list of executions matching criteria you provided, if your storage implements
  `QueryableJobExecutionStorageInterface <https://github.com/yokai-php/batch/tree/1.x/src/Storage/QueryableJobExecutionStorageInterface.php>`__;
* stop a running job execution, if your storage implements
  `StoppableJobExecutionStorageInterface <https://github.com/yokai-php/batch/tree/1.x/src/Storage/StoppableJobExecutionStorageInterface.php>`__,
  see :doc:`/core-concepts/stopping-a-job`;
* store a job execution only if the one stored is still running, if your storage implements
  `ConditionalJobExecutionStorageInterface <https://github.com/yokai-php/batch/tree/1.x/src/Storage/ConditionalJobExecutionStorageInterface.php>`__,
  see :doc:`/core-concepts/dead-process`.

A job execution that has ended is never stored back as pending or running:
the built-in storages throw a ``JobExecutionAlreadyFinishedException`` instead,
see :doc:`what if the process was alive after all? </core-concepts/dead-process>`.

.. warning::
   Sometimes the storage may implement these interfaces,
   but due to the way executions are stored, it might not be recommended to rely heavily on these extra methods.

How can I query the stored Job Executions?
------------------------------------------------------------

A storage implementing ``QueryableJobExecutionStorageInterface``
accepts a `Query <https://github.com/yokai-php/batch/tree/1.x/src/Storage/Query.php>`__
in its ``query`` method, and returns the matching executions.
Do not create a ``Query`` yourself, build it with the
`QueryBuilder <https://github.com/yokai-php/batch/tree/1.x/src/Storage/QueryBuilder.php>`__.

Every method of the builder returns the builder, and is optional.
A builder without any filter matches every execution.

.. literalinclude:: job-execution-storage/failed-executions.php
   :language: php

Which filters are available?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Filters are combined with a logical AND.
When a filter receives many values, an execution has to match one of them.

``jobs(array $names)``
   Executions of one of these job names.

``ids(array $ids)``
   Executions having one of these ids.

``statuses(array $statuses)``
   Executions having one of these ``BatchStatus`` (``Pending``, ``Running``, ``Stopped``, ``Completed``,
   ``Abandoned`` or ``Failed``).

``startTime(?DateTimeInterface $from, ?DateTimeInterface $to)``
   Executions started in this time frame, boundaries included.
   Each boundary is optional.
   An execution that has not started yet never matches.

``endTime(?DateTimeInterface $from, ?DateTimeInterface $to)``
   Same as ``startTime()``, for the end of the execution.
   An execution that has not ended yet never matches.

``heartbeat(?DateTimeInterface $from, ?DateTimeInterface $to)``
   Executions whose last sign of life is in this time frame: their heartbeat
   (``JobExecution::$heartbeatAt``), or their start time when they have none.
   An execution that has not started yet never matches.
   See :doc:`/core-concepts/dead-process`.

Passing ``null`` for both boundaries of ``startTime()``, ``endTime()`` or ``heartbeat()`` removes the filter.
A ``$from`` after ``$to`` throws an exception.

How do I sort and paginate the result?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

``sort()`` accepts one of the cases of the
`SortDirection <https://github.com/yokai-php/batch/tree/1.x/src/Storage/SortDirection.php>`__ enum:
``StartAsc``, ``StartDesc``, ``EndAsc`` or ``EndDesc``.
The built-in storages sort executions with the same date by id, so that pages neither repeat nor skip one.
Without it, the order of the result is not defined.

``limit(int $limit, int $offset)`` selects a page of the result.
The limit must be at least 1, and the offset at least 0.

.. warning::
   Without calling ``limit()``, a query returns at most **10** executions, starting at the first one.

What else can I do with a query?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The storage has three more methods, that take the same ``Query``:

* ``overview()`` returns the same executions as ``query()``, filtered, sorted and paginated the same way,
  but as a `JobExecutionOverview <https://github.com/yokai-php/batch/tree/1.x/src/Storage/JobExecutionOverview.php>`__:
  only the id, the job name, the status and the dates (launch, start and end).
  The parameters, the summary, the failures, the warnings, the child executions and the logs are not loaded.
* ``count()`` returns the number of matching executions.
  The limit and the offset are ignored, so you can use it to compute the number of pages.
* ``purge()`` removes every matching execution, whatever the limit and the offset.

Use ``overview()`` to list executions: the user interface of the Symfony bundle does it.
The warnings and the logs of an execution can be large, and ``query()`` loads them all.

An overview is not a ``JobExecution``, so it cannot be stored back:
call ``retrieve()`` to get the complete execution before you change and store it.

What if my storage cannot be queried?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

There is no fallback: a storage that does not implement ``QueryableJobExecutionStorageInterface``
has no ``query`` method.
Check it with ``instanceof``, as in the example above, when you depend on the generic
``JobExecutionStorageInterface``.

The ``NullJobExecutionStorage`` is the only built-in storage that cannot be queried:
it does not even implement ``ListableJobExecutionStorageInterface``, and its ``retrieve`` method throws.
The other ones are all queryable: ``FilesystemJobExecutionStorage``, ``DoctrineDBALJobExecutionStorage``
and ``InMemoryJobExecutionStorage``.

.. note::
   The filesystem storage reads every file, then filters and sorts in memory.
   It keeps an overview of each matching execution, not the complete execution:
   ``query()`` reads again the files of the requested page only.
   The DBAL storage lets the database do it, and is the one to use when you have many executions:
   its ``overview()`` does not even read the columns it does not need.

What happens to the logs of a removed Job Execution?
------------------------------------------------------------

``remove()`` and ``purge()`` delete the :doc:`logs </core-concepts/job-execution-logger>` of the executions too,
before the executions themselves.
If logs cannot be deleted, the execution stays: fix the cause, then remove it again.

.. warning::
   Do not remove an execution that is still running:
   if its logs are stored apart (in files, for instance), the lines it logs afterward are lost.

.. note::
   The ``InMemoryJobExecutionStorage``, made for tests, keeps the job execution objects:
   removing an execution does not delete its logs.

An execution is never removed without its logs: ``purge()`` only removes the executions it has read,
once their logs are deleted.
An execution that starts to match the query during the purge (a job execution that ends, when you purge by status)
is either removed with its logs, or left as it is for the next purge.

The ``DoctrineDBALJobExecutionStorage`` purges by batches of 1,000 executions, ordered by id:
it reads them, deletes their logs, then deletes these executions by their ids.
If logs cannot be deleted, the executions of the previous batches are already removed, the others stay.
To find the logs to delete, the database reads the logs column of every matching execution,
even when it contains the logs themselves (with the in-memory logger).

What types of storages exist?
------------------------------------------------------------

**Built-in storages:**

* `NullJobExecutionStorage <https://github.com/yokai-php/batch/tree/1.x/src/Storage/NullJobExecutionStorage.php>`__:
  do not persist any job execution.
* `FilesystemJobExecutionStorage <https://github.com/yokai-php/batch/tree/1.x/src/Storage/FilesystemJobExecutionStorage.php>`__:
  store job executions to a file on local filesystem.

**Storages from bridges:**

* From ``doctrine/dbal`` bridge:

  * `DoctrineDBALJobExecutionStorage <https://github.com/yokai-php/batch-doctrine-dbal/blob/1.x/src/DoctrineDBALJobExecutionStorage.php>`__:
    store job executions to a relational database.

**Storages for testing purpose:**

* `InMemoryJobExecutionStorage <https://github.com/yokai-php/batch/tree/1.x/src/Test/Storage/InMemoryJobExecutionStorage.php>`__:
  store executions in a private var that can be accessed afterwards in your tests.
