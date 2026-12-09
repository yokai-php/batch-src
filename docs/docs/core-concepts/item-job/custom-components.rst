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
* `FlushableInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/FlushableInterface.php>`__:
  its ``flush()`` method is called by the item job at the end of the execution,
  once the last batch of items has been written.

The item job calls them on the reader, then the processor, then the writer.

Before calling ``initialize()`` on a component, the item job gives it the job execution context
if it implements one of the :doc:`*Aware interfaces </core-concepts/aware-interfaces>`.
This means the job execution, the job parameters and the summary are available in ``initialize()``.

.. literalinclude:: custom-components/lifecycle.php
   :language: php

.. warning::
   ``flush()`` is only called when the item job reaches its end.
   If an exception stops the job, :doc:`as described here </core-concepts/item-job/error-handling>`,
   it is not called: do not rely on it to release a resource that must always be released.

How do I write a component that decorates another one?
------------------------------------------------------------

The item job only knows its three components. It does not know the ones that your component may be wrapping.
So when you decorate a reader, a processor or a writer, you are responsible for propagating to the decorated
component what the item job did for yours:

* the job execution context (the :doc:`*Aware interfaces </core-concepts/aware-interfaces>`);
* the ``initialize()`` and ``flush()`` calls.

Extend
`AbstractElementDecorator <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/AbstractElementDecorator.php>`__
and it is done for you.
You only have to implement ``getDecoratedElements()``, and return the components you are wrapping.
For each of them, the decorator will:

* call ``setJobExecution()``, ``setJobParameters()`` and ``setSummary()``,
  when the component implements the matching interface;
* call ``initialize()`` when your decorator is initialized, if the component implements ``InitializableInterface``;
* call ``flush()`` when your decorator is flushed, if the component implements ``FlushableInterface``.

.. literalinclude:: custom-components/decorator.php
   :language: php

The decorator is itself a
`JobExecutionAwareInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/JobExecutionAwareInterface.php>`__,
so you can use ``getJobExecution()`` in your own code.
If you override ``initialize()`` or ``flush()``, do not forget to call the parent method.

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
* ``flushElement($element)``

Each of them does nothing if the component does not implement the matching interface.
You still have to implement ``InitializableInterface``, ``FlushableInterface`` and ``JobExecutionAwareInterface``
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
