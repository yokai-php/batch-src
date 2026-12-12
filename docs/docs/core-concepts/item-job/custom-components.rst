How do I write my own item job components?
============================================================

Writing an item reader, an item processor or an item writer is as simple as implementing its interface.
This page covers what you need when your component needs a bit more than that:

* running some logic before and after the job (open and close a file, a connection...);
* wrapping another component (decorating it);
* writing more than one item for each item read.

.. _lifecycle-interfaces:

How do I run logic before and after the job?
------------------------------------------------------------

Any item reader, item processor or item writer can implement two optional interfaces:

* `InitializableInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/InitializableInterface.php>`__:
  its ``initialize()`` method is called by the
  `ItemJob <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/ItemJob.php>`__
  at the beginning of the execution, before the reader is asked for the first item.
* `TerminableInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/TerminableInterface.php>`__:
  its ``terminate()`` method is called by the item job at the end of the execution, **whatever its outcome**.
  It receives a ``BatchStatus`` that tells how the item job ended:

  * ``Completed``: every item was read, processed and written, the last batch included;
  * ``Failed``: an exception stopped the job, :doc:`as described here </core-concepts/item-job/error-handling>`;
  * ``Stopped``: the job was stopped before its end, on request, after a batch:
    the items read so far were written, see :doc:`/core-concepts/stopping-a-job`.

The item job calls them on the reader, then the processor, then the writer.

Before calling ``initialize()`` on a component, the item job gives it the job execution context
if it implements one of the :doc:`*Aware interfaces </core-concepts/aware-interfaces>`.
This means the job execution, the job parameters and the summary are available in ``initialize()``.

In ``terminate()``, a component releases what it acquired (a file, a connection, a lock...).
When the status is successful (``$status->isSuccessful()``), it also finalizes its output.
Otherwise, what it does with an incomplete output is up to the component:
the built-in file writers close their file and keep it, unless told otherwise
(see :ref:`what happens to the files of a failed job <partial-output>`).

.. literalinclude:: custom-components/lifecycle.php
   :language: php

What does the item job guarantee?

* ``terminate()`` is called once on every component that was initialized
  (twice on an object that is, for instance, both the processor and the writer of the job).
* If ``initialize()`` throws, ``terminate()`` is not called on this component, nor on the following ones:
  the component must release what it acquired before throwing.
  The components that were initialized before it are terminated with ``Failed``.
* If ``terminate()`` throws while the job is failing, the error is logged in the job execution,
  the other components are still terminated, and the error that made the job fail is the one reported.
* If ``terminate()`` throws while the job is completing, the following components are terminated with ``Failed``,
  and the job fails with this error.

.. warning::
   ``terminate()`` is called by the item job, in the PHP process that runs it.
   If this process is killed (out of memory, ``SIGKILL``, server shutdown...), no component is called.

.. _partial-output:

What happens to the files of a failed job?
------------------------------------------------------------

The built-in file writers, ``JsonLinesWriter`` and the ``FlatFileWriter`` of the
:doc:`OpenSpout bridge </bridges/openspout>`, close their file whatever the outcome of the job.
When the job does not complete, the file is **kept**, and contains the items written so far.
Such a file may look complete: a CSV or JSON Lines file can be truncated after any line,
and an XLSX or ODS file is a valid one, with fewer rows.

Checking the status of the job execution before using the file is up to you,
or to the steps or jobs that run after this one.
If you prefer, these writers have two options:

* ``onFailure: PartialOutput::Delete``: the file is deleted when the job does not complete;
* ``temporarySuffix: '.partial'``: the file is written under a temporary name (here ``<path>.partial``),
  and renamed to its path only when the job completes.
  When the job does not complete, the temporary file is kept, or deleted with ``PartialOutput::Delete``.
  A file found at the path itself is not touched: it is the output of a previous execution.

.. literalinclude:: custom-components/partial-output.php
   :language: php

How do I write a component that decorates another one?
------------------------------------------------------------

The item job only knows its three components. It does not know the ones that your component may be wrapping.
So when you decorate a reader, a processor or a writer, you are responsible for propagating to the decorated
component what the item job did for yours:

* the job execution context (the :doc:`*Aware interfaces </core-concepts/aware-interfaces>`);
* the ``initialize()`` and ``terminate()`` calls.

Extend
`AbstractElementDecorator <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/AbstractElementDecorator.php>`__
and it is done for you.
You only have to implement ``getDecoratedElements()``, and return the components you are wrapping.
For each of them, the decorator will:

* call ``setJobExecution()``, ``setJobParameters()`` and ``setSummary()``,
  when the component implements the matching interface;
* call ``initialize()`` when your decorator is initialized, if the component implements ``InitializableInterface``;
* call ``terminate()`` with the same status when your decorator is terminated,
  if the component implements ``TerminableInterface``.

The decorator gives the same guarantees as the item job, for the components it wraps:
when one of them fails to initialize, the ones initialized before it are terminated with ``Failed``;
when one of them fails to terminate, the others are terminated all the same.

.. literalinclude:: custom-components/decorator.php
   :language: php

The decorator is itself a
`JobExecutionAwareInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/JobExecutionAwareInterface.php>`__,
so you can use ``getJobExecution()`` in your own code.
If you override ``initialize()`` or ``terminate()``, do not forget to call the parent method.

.. note::
   Most built-in components that wrap others are built this way,
   for instance ``ChainProcessor``, ``ChainWriter`` or ``SequenceReader``.

How do I propagate the context when I cannot extend a class?
------------------------------------------------------------

Your component may already have to extend another class.
Use
`ElementConfiguratorTrait <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/ElementConfiguratorTrait.php>`__
instead: it is what ``AbstractElementDecorator`` is built on.
It provides three methods you can call for each component you wrap:

* ``configureElementJobContext($element, $jobExecution)``
* ``initializeElement($element)``
* ``terminateElement($element, $status)``

Each of them does nothing if the component does not implement the matching interface.
When you wrap more than one component, use ``initializeElements($elements, $jobExecution)``
and ``terminateElements($elements, $status, $jobExecution)`` instead:
they configure, initialize and terminate a list of components with the guarantees described above.
You still have to implement ``InitializableInterface``, ``TerminableInterface`` and ``JobExecutionAwareInterface``
on your class, so that the item job calls it.

.. literalinclude:: custom-components/configurator-trait.php
   :language: php

.. _expand-processed-item:

How do I write many items for one item read?
------------------------------------------------------------

An item processor returns one item for each item it receives.
When you need more, return an
`ExpandProcessedItem <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/ExpandProcessedItem.php>`__
that contains the items to write.
It accepts any ``iterable``: an array, a generator...

The item job writes every item it contains, as if the processor had returned them one by one,
in the batches defined by the batch size of the job.
Every one of them keeps the index of the item read:
the item writer receives this index several times (see :doc:`what an item writer receives </core-concepts/item-job/item-writer>`).
The ``write`` counter of the summary counts the expanded items, and ``processed`` counts the item read, only once.

.. literalinclude:: custom-components/expand.php
   :language: php

.. note::
   An ``ExpandProcessedItem`` without any item writes nothing for the item read.
   This is different from skipping it, as it still counts as processed.

.. seealso::
   | :doc:`What is an item job? </core-concepts/item-job>`
   | :doc:`How does an item job handle errors? </core-concepts/item-job/error-handling>`
   | :doc:`\*Aware interfaces </core-concepts/aware-interfaces>`
