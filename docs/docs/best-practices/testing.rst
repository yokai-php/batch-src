Testing your jobs
============================================================

The ``yokai/batch`` package ships with a few classes dedicated to tests,
in the ``Yokai\Batch\Test`` namespace.
They keep everything in memory, so your tests stay fast and need no database nor filesystem.

The examples of this page are `PHPUnit <https://phpunit.de>`__ tests.
``TestDebugComponent`` and ``JobExecutionStorageTestTrait`` call PHPUnit assertions:
use them in your tests only.

How do I test an item job from end to end?
------------------------------------------------------------

Build the :doc:`item job </core-concepts/item-job>` with the real components you want to test,
and replace the ones that touch the outside world:

* `InMemoryWriter <https://github.com/yokai-php/batch/blob/1.x/src/Test/Job/Item/Writer/InMemoryWriter.php>`__
  is an item writer that keeps what it received.
  ``getItems()`` returns all written items, ``getBatchItems()`` returns them grouped by call to ``write()``,
  so you can also check the batch size.
  ``getBatchIndexes()`` returns the index of these items in the reader, grouped the same way.
* `InMemoryJobExecutionStorage <https://github.com/yokai-php/batch/blob/1.x/src/Test/Storage/InMemoryJobExecutionStorage.php>`__
  is a job execution storage that keeps all stored executions.
  ``getExecutions()`` returns them.

Then, run the job with a
`JobExecutor <https://github.com/yokai-php/batch/blob/1.x/src/Job/JobExecutor.php>`__.
Calling ``execute()`` on the item job directly is enough to fill the summary and the warnings,
but only the job executor sets the status, the start time and the end time of the
:doc:`job execution </core-concepts/job-execution>`.
Give it a ``FrozenClock`` to control these dates, see :doc:`the clock </core-concepts/clock>`.
The item job stores its progress through a ``JobExecutionTicker``: give it the same storage and the same clock.

.. literalinclude:: testing/item-job-test.php
   :language: php

What if the job fails?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The job executor catches the exception.
The test only has to check the status, and the failures of the job execution.
This is shown by the second test of the example above.
See :doc:`how an item job handles errors </core-concepts/item-job/error-handling>`.

How do I test code that launches a job?
------------------------------------------------------------

A service or a controller that launches a job should depend on
`JobLauncherInterface <https://github.com/yokai-php/batch/blob/1.x/src/Launcher/JobLauncherInterface.php>`__.
In tests, you do not want to execute the job: you only want to know what the code asked for.
This is the purpose of two classes:

* `BufferingJobLauncher <https://github.com/yokai-php/batch/blob/1.x/src/Test/Launcher/BufferingJobLauncher.php>`__
  is a job launcher that does not execute anything.
  It creates a job execution for every call to ``launch()``, remembers it, and returns it.
  ``getExecutions()`` returns them in the order they were launched.
  The job execution is still ``Pending``.
* `SequenceJobExecutionIdGenerator <https://github.com/yokai-php/batch/blob/1.x/src/Test/Factory/SequenceJobExecutionIdGenerator.php>`__
  is an ID generator that returns the IDs you gave it, one after the other.
  The ``BufferingJobLauncher`` needs one, and it makes the IDs of the executions predictable.
  Once all IDs have been used, it returns an empty string.
* `FrozenClock <https://github.com/yokai-php/batch/blob/1.x/src/Test/Clock/FrozenClock.php>`__
  is a clock that returns the date you gave it.
  The ``BufferingJobLauncher`` needs a clock too, and this one makes the launch date of the executions predictable.

The configuration you pass to ``launch()`` is available as the parameters of the job execution.
The launcher also adds the ``_id`` parameter, unless you provided one.

.. literalinclude:: testing/launcher-test.php
   :language: php

In a Symfony application, a functional test can do the same thing.
The ``service://service`` launcher of the
:doc:`Symfony Framework bridge </bridges/symfony-framework>` can point to any service of your choice:
register a ``BufferingJobLauncher`` as a service in the ``test`` environment, and use it as your launcher.

How do I check how my components are used by a job?
------------------------------------------------------------

An item job gives some context to the components it runs, and calls ``initialize()`` and ``terminate()`` on them.
You must take care of this yourself when your component decorates another one,
see :ref:`how to write a component that decorates another one <lifecycle-interfaces>`.

These classes wrap a component, delegate every call to it, and remember how they were used:

* `TestDebugReader <https://github.com/yokai-php/batch/blob/1.x/src/Test/Job/Item/Reader/TestDebugReader.php>`__
* `TestDebugProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Test/Job/Item/Processor/TestDebugProcessor.php>`__
* `TestDebugWriter <https://github.com/yokai-php/batch/blob/1.x/src/Test/Job/Item/Writer/TestDebugWriter.php>`__

They all extend
`TestDebugComponent <https://github.com/yokai-php/batch/blob/1.x/src/Test/Job/Item/TestDebugComponent.php>`__,
which provides the assertions:

``assertWasConfigured()``
   The component received the job execution, the job parameters and the summary
   (the :doc:`*Aware interfaces </core-concepts/aware-interfaces>`).

``assertWasNotConfigured()``
   It received none of them.

``assertWasUsed()``
   The component was initialized, terminated, and used.
   Used means that ``read()``, ``process()`` or ``write()`` was called, depending on the class.

``assertWasNotUsed()``
   The component was not used, and by default not initialized and not terminated.
   Give ``true`` as the ``$initialized`` or ``$terminated`` argument if it must have been initialized or terminated.

``assertWasTerminatedWith()``
   The component was terminated exactly once, with the given ``BatchStatus``.
   Use it to check what a component does when the job fails.

.. literalinclude:: testing/lifecycle-test.php
   :language: php

The test above fails if ``LimitReader`` forgets to propagate the job execution context, or the call to ``terminate()``,
to the reader it decorates.

.. note::
   Use them with the item job as above.
   Their ``configure()`` method is marked ``@internal``: do not call it in your tests.
   The ``initialize()`` method of a debug component also resets what it remembers:
   the assertions only concern the last execution.

How do I test my own job execution storage?
------------------------------------------------------------

Implement the interfaces your storage supports, then write a test for each of its methods:
store, retrieve, remove, and list or query if you support them.
The :doc:`storage contract </core-concepts/job-execution-storage>` has exceptions too:
``JobExecutionNotFoundException`` when an execution does not exist,
``CannotRemoveJobExecutionException`` when it cannot be removed,
and ``CannotStoreJobExecutionException`` when it cannot be stored.
Check them with ``expectException()``.

`JobExecutionStorageTestTrait <https://github.com/yokai-php/batch/blob/1.x/src/Test/Storage/JobExecutionStorageTestTrait.php>`__
brings one method to your test case: ``assertExecutions()``.
It compares the job executions returned by your storage with a list of ``[jobName, executionId]`` couples.
The order matters.

.. literalinclude:: testing/storage-test.php
   :language: php

The tests of the
`FilesystemJobExecutionStorage <https://github.com/yokai-php/batch/blob/1.x/src/Storage/FilesystemJobExecutionStorage.php>`__
use this trait too.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`What is a job launcher? </core-concepts/job-launcher>`
   | :doc:`How do I write my own item job components? </core-concepts/item-job/custom-components>`
