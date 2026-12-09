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

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`
   | :doc:`What is a job launcher? </core-concepts/job-launcher>`
