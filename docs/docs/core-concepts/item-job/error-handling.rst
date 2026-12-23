How does an item job handle errors?
============================================================

An item job reads, processes and writes many items.
When something goes wrong with one of them, you have to decide whether
the whole job must stop, or only this item must be left out.

The item job makes this decision depending on the exception thrown:

* a
  `SkipItemException <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Exception/SkipItemException.php>`__
  thrown by the item processor skips the item, and the job goes on;
* any other exception stops the job, and the job execution is marked as failed.

How do I skip an item?
------------------------------------------------------------

Throw a ``SkipItemException`` from your
:doc:`item processor </core-concepts/item-job/item-processor>`.
The item is never written, and the item job goes on with the next one.

There are 3 static constructors, depending on what you want to leave on the job execution:

* ``SkipItemException::justSkip()``: it is normal to skip this item, nothing else is reported.
* ``SkipItemException::withWarning()``: something seems weird with this item, a warning with your message is added.
* ``SkipItemException::onError()``: an error occurred, a warning describing the exception is added.

Each of them accepts an optional ``$context`` array, that is only sent to the job execution logger,
at the ``debug`` level (``Skipping item 120.``, with your context).
The item itself is never logged.

.. literalinclude:: error-handling/skip-items.php
   :language: php

.. warning::
   Only the item processor is protected this way.
   A ``SkipItemException`` thrown by an item reader or an item writer is not caught by the item job,
   and is handled like any other exception.

What is left on the job execution when an item is skipped?
------------------------------------------------------------

Every skipped item increments the ``skipped`` counter of the
`summary <https://github.com/yokai-php/batch/blob/1.x/src/Summary.php>`__.
Then, depending on the constructor used, the item job leaves more information on the
:doc:`job execution </core-concepts/job-execution>`:

``justSkip()``
   Nothing more.

``withWarning()``
   A `Warning <https://github.com/yokai-php/batch/blob/1.x/src/Warning.php>`__
   with your message.
   Its context contains ``itemIndex`` (the index the item had in the reader) and ``item``,
   a scalar representation of the item: never the item itself.

``onError()``
   The ``errored`` counter of the summary is incremented, and a warning ``An error occurred.`` is added.
   Its context contains ``itemIndex``, ``item``, and the ``class``, ``message``, ``code`` and ``trace``
   of the exception you provided.

Warnings do not change the status of the job execution: a job that skipped items is still ``Completed``.

Each warning is also mentioned in one line of the job execution logger, at the ``warning`` level:
its message, followed by the index of the item (``An error occurred on item 120.``).
The context of the warning, with the item and the exception, is not logged: read it from the job execution,
or in the user interface of the :doc:`Symfony bundle </bridges/symfony-framework>`.
An item skipped with ``justSkip()`` leaves no warning: it is mentioned by the ``debug`` line only.
A :ref:`skip cause of your own <custom-skip-cause>` that leaves no warning leaves no line in the logs
(see :ref:`what is in the logs of a job execution <job-execution-logs>`).

Every warning is counted, but the job execution does not keep every warning in full:
by default, the first 1,000 warnings are kept with a reduced context, the following ones are only counted,
and only the first 10 errors keep the whole trace of their exception.
See :doc:`what is kept, and how to change it </core-concepts/warning-policy>`.

.. note::
   The index is the key your item reader provided for the item.
   Most readers use incremental integers, but some may use something more meaningful, such as a line number.
   It is the same index for an item skipped in the item processor of a
   `TransformingWriter <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Writer/TransformingWriter.php>`__,
   as the item writer receives every item with its index
   (see :doc:`what an item writer receives </core-concepts/item-job/item-writer>`).

What is in the summary of an item job?
------------------------------------------------------------

The item job maintains the following counters in the
`summary <https://github.com/yokai-php/batch/blob/1.x/src/Summary.php>`__
of its job execution:

``read``
   Number of items returned by the item reader.

``processed``
   Number of items the item processor did not skip.

``skipped``
   Number of items skipped by the item processor.

``write``
   Number of items sent to the item writer.
   When the item processor returns an :ref:`ExpandProcessedItem <expand-processed-item>`,
   every produced item counts.

``warnings``
   Number of warnings added to the job execution, including those that were only counted
   (see the :doc:`warning policy </core-concepts/warning-policy>`).
   It is maintained by the job execution, whatever the job.

A counter is created when it is incremented for the first time:
``skipped`` is absent from the summary of a job that skipped nothing.
Two other counters are incremented by the cause of the skip: ``errored`` by ``onError()``,
and ``invalid`` by the :doc:`Symfony Validator bridge </bridges/symfony-validator>`.

.. _custom-skip-cause:

How do I report a custom cause?
------------------------------------------------------------

The three static constructors cover most needs.
For anything else, create your own
`SkipItemCauseInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Exception/SkipItemCauseInterface.php>`__.
The item job calls its ``report()`` method when the item is skipped, with the job execution,
the index of the item and the item itself.
You are free to leave anything you want on the job execution: summary values, warnings...
To leave a warning about the item, build its context with ``JobExecution::describeSkippedItem()``:
the index of the item, and its representation when the warning is to be kept.

Then throw a ``SkipItemException`` yourself, with your cause as the second argument.

.. literalinclude:: error-handling/skip-cause.php
   :language: php

What happens with any other exception?
------------------------------------------------------------

The item job stops right there: it terminates its components, and lets the exception go up.
This is true for exceptions thrown by the item reader, the item processor and the item writer.
In that case:

* items already written by previous batches stay written, and the ones waiting for the next batch are not;
* the ``terminate()`` method of the
  :ref:`TerminableInterface <lifecycle-interfaces>` components is called with the ``Failed`` status,
  so they can release their resources (the files of the built-in file writers are closed and
  :ref:`kept by default <partial-output>`);
* the
  `JobExecutor <https://github.com/yokai-php/batch/blob/1.x/src/Job/JobExecutor.php>`__
  catches the exception, and adds a
  `Failure <https://github.com/yokai-php/batch/blob/1.x/src/Failure.php>`__
  built from it to the job execution;
* the status of the job execution is ``Failed``.

How do I change the status of a job that failed?
------------------------------------------------------------

Before choosing the status, the ``JobExecutor`` dispatches an
`ExceptionEvent <https://github.com/yokai-php/batch/blob/1.x/src/Event/ExceptionEvent.php>`__
to the event dispatcher you gave it (if any).
The status is ``Failed`` unless a listener calls ``setStatus()`` on the event.
The components of the item job were already terminated at that point: they received ``Failed``,
whatever status the listener chooses.
The failure is added to the job execution in all cases.
The other events of a job execution are listed in :doc:`/core-concepts/events`.

.. literalinclude:: error-handling/exception-listener.php
   :language: php

.. seealso::
   | :doc:`What is an item job? </core-concepts/item-job>`
   | :doc:`What is an item processor? </core-concepts/item-job/item-processor>`
   | :doc:`How do I write my own item job components? </core-concepts/item-job/custom-components>`
   | :doc:`What is a job execution? </core-concepts/job-execution>`
