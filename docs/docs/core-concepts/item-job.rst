Item Job
============================================================

What is an item job?
------------------------------------------------------------

The library allows you to declare and execute jobs, but wait why did we
name it batch then? There you are, the ``ItemJob`` is where batch
processing actually starts.

This is just a job that has been prepared to batch handle items.

If you are familiar with the concept of an `ETL <https://en.wikipedia.org/wiki/Extract,_transform,_load>`__,
this is pretty much the same.

Architecture
------------------------------------------------------------

.. image:: /_static/images/diagram/item-job.class.svg
.. image:: /_static/images/diagram/item-job.sequence.svg

How to create an item job?
------------------------------------------------------------

The item job allows you to split your logic into 3 different components:

* an :doc:`item reader </core-concepts/item-job/item-reader>`: stands for **Extract** in ETL
* an :doc:`item processor </core-concepts/item-job/item-processor>`: stands for **Transform** in ETL
* an :doc:`item writer </core-concepts/item-job/item-writer>`: stands for **Load** in ETL

.. toctree::
   :hidden:

   item-job/item-reader
   item-job/item-processor
   item-job/item-writer
   item-job/error-handling
   item-job/custom-components

.. literalinclude:: item-job/item-job.php
   :language: php

How many items are written at once?
------------------------------------------------------------

The first argument of the ``ItemJob`` is the batch size.
Processed items are written by the item writer in batches of this size,
and the last batch contains what remains.

In the example above, the 3 items are written in two batches: the first two, then the last one.

.. _item-job-progress:

How often is the progress stored?
------------------------------------------------------------

The last argument of the ``ItemJob`` is a
`JobExecutionTicker <https://github.com/yokai-php/batch/tree/1.x/src/Job/JobExecutionTicker.php>`__.
After each batch, it stores the job execution, but only if an interval of time has elapsed since it last stored it:
5 seconds by default.
Storing a job execution costs more as the job execution grows, with its summary, its warnings and its logs:
storing it after each batch would make a long job slower and slower.

The job execution is always stored after the last batch, even when no item was written.
While the job is running, the progress you read from the storage, in the user interface for instance,
can be one interval late: reload the page to see it move.
A batch that lasts longer than the interval is followed by a store after each batch.

The interval is configurable, for all jobs and for some jobs, by name:

.. code-block:: php

    use Yokai\Batch\Job\JobExecutionTicker;

    // 10 seconds for all jobs, 60 seconds for the "import" job, after each batch for the "export" job
    $ticker = new JobExecutionTicker($executionStorage, $clock, 10, ['import' => 60, 'export' => 0]);

A child job that has no interval of its own uses the one of its closest parent that has one.
An interval of ``0`` stores the job execution after each batch.
With the Symfony bundle, see :ref:`the progress configuration <symfony-progress>`.

Each time it stores the job execution, the ticker also checks whether a stop was requested:
if so, the item job stops after this batch, see :doc:`/core-concepts/stopping-a-job`.

What happens when something goes wrong?
------------------------------------------------------------

An item processor can skip an item, and any other exception stops the job.
The :doc:`item job errors page </core-concepts/item-job/error-handling>` explains
what is left on the job execution in each case, and what the summary contains.

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`
   | :doc:`What is a job launcher? </core-concepts/job-launcher>`
   | :doc:`How does an item job handle errors? </core-concepts/item-job/error-handling>`
   | :doc:`How do I write my own item job components? </core-concepts/item-job/custom-components>`
