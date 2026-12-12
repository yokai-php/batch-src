What events are dispatched during a job execution?
============================================================

Yokai Batch dispatches events at key moments of a job execution.
They let you react (notify, measure, change a status...) without touching your jobs.

All events are dispatched through any `PSR-14 <https://www.php-fig.org/psr/psr-14/>`__ event dispatcher.
Each of them extends
`JobEvent <https://github.com/yokai-php/batch/blob/1.x/src/Event/JobEvent.php>`__,
and gives you the :doc:`job execution </core-concepts/job-execution>` through ``getExecution()``.

Which events exist?
------------------------------------------------------------

.. list-table::
   :header-rows: 1
   :widths: 25 35 40

   * - Event
     - Dispatched by
     - When
   * - `PreExecuteEvent <https://github.com/yokai-php/batch/blob/1.x/src/Event/PreExecuteEvent.php>`__
     - `JobExecutor <https://github.com/yokai-php/batch/blob/1.x/src/Job/JobExecutor.php>`__
     - The execution is ``Running`` and stored, the job is about to be executed.
   * - `ExceptionEvent <https://github.com/yokai-php/batch/blob/1.x/src/Event/ExceptionEvent.php>`__
     - ``JobExecutor``
     - The job threw an exception, before the final status is chosen.
   * - `PostExecuteEvent <https://github.com/yokai-php/batch/blob/1.x/src/Event/PostExecuteEvent.php>`__
     - ``JobExecutor``
     - The job is over (successfully or not), and the execution has been stored with its final status.
   * - `PreWriteEvent <https://github.com/yokai-php/batch/blob/1.x/src/Event/PreWriteEvent.php>`__
     - `DispatchEventsWriter <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Writer/DispatchEventsWriter.php>`__
     - Before each call to the decorated writer.
   * - `PostWriteEvent <https://github.com/yokai-php/batch/blob/1.x/src/Event/PostWriteEvent.php>`__
     - ``DispatchEventsWriter``
     - After each successful call to the decorated writer.

What can a listener do with each event?
------------------------------------------------------------

Events do not carry anything else than the job execution (and the exception for ``ExceptionEvent``).
The job execution is mutable: a listener can read it, but also add a warning, change the summary...

``PreExecuteEvent``
   The execution status is ``Running``, and its start time is set.
   Whatever you change on the execution (but its status, replaced at the end) is stored with it.

``ExceptionEvent``
   ``getException()`` gives the exception that stopped the job.
   Call ``setStatus()`` to choose the final status of the execution.
   It is ``Failed`` by default.
   The exception is added to the job execution as a failure whatever the status you choose.
   See :doc:`how to change the status of a job that failed </core-concepts/item-job/error-handling>`.

``PostExecuteEvent``
   The status and the end time are final.
   This event is dispatched after the job executor stored the execution for the last time.
   Changes you make on the execution are therefore not stored by the job executor.

``PreWriteEvent`` and ``PostWriteEvent``
   The execution is the one of the item job that is writing.
   They are dispatched once per call to the writer, so once per batch of items.
   The items themselves are not part of the events.
   If the decorated writer throws, no ``PostWriteEvent`` is dispatched.

.. note::
   Every execution gets its own events.
   When a :doc:`job with children </core-concepts/job-with-children>` runs, the events of each child
   are dispatched too, with the child execution, provided its job executor has an event dispatcher.
   Check ``getParentExecution()`` if you only care about the root execution.

What happens if a listener throws an exception?
------------------------------------------------------------

It depends on who dispatches the event:

* the ``JobExecutor`` does not protect itself: the exception goes up to whoever launched the job,
  and the execution is left as it was (a ``PreExecuteEvent`` listener leaves it ``Running``);
* the ``DispatchEventsWriter`` catches it, and logs an error
  (``An error occurred while dispatching event.``) on the job execution logger.
  The job goes on.

How do I plug an event dispatcher without a framework?
------------------------------------------------------------

The ``JobExecutor`` takes an optional dispatcher as its third constructor argument.
This is the only way to get the 3 execution events.
Without any dispatcher (``null``), nothing is dispatched.
``JobWithChildJobs::withAnonymousChildren()`` also accepts it, to build the executor of its children.

The write events are only dispatched if you decorate your writer with a ``DispatchEventsWriter``.
It requires a dispatcher.

.. literalinclude:: events/standalone.php
   :language: php

How do I listen to events with Symfony?
------------------------------------------------------------

The :doc:`Symfony Framework bridge </bridges/symfony-framework>` gives the ``JobExecutor``
the ``Symfony\Contracts\EventDispatcher\EventDispatcherInterface`` service when there is one.
It is a PSR-14 dispatcher, so any regular Symfony listener works.

.. literalinclude:: events/notify-on-completion.php
   :language: php

The bundle does not wire any ``DispatchEventsWriter``: decorate your writers yourself,
by injecting the event dispatcher in a service definition of your own.

.. literalinclude:: events/measure-write-duration.php
   :language: php

Does the library listen to its own events?
------------------------------------------------------------

Yes, once.
The
`YokaiBatchLogger <https://github.com/yokai-php/batch/blob/1.x/src/Logger/YokaiBatchLogger.php>`__
listens to ``PreExecuteEvent`` and ``PostExecuteEvent``.
This is how it knows which job execution logger to write to while a job is running.
The Symfony Framework bridge registers these listeners for you.
Outside of Symfony, you have to register them in your own dispatcher.

.. seealso::
   | :doc:`How does an item job handle errors? </core-concepts/item-job/error-handling>`
   | :doc:`What is an item writer? </core-concepts/item-job/item-writer>`
   | :doc:`What is a job execution? </core-concepts/job-execution>`
