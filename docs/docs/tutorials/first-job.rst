Tutorial: Creating your first Job
============================================================

In this tutorial, you will write a job that imports products from a file, and you will read what it left behind.
It only needs ``yokai/batch``, no framework and no bridge: everything below comes from the core library.

.. code-block:: console

    composer require yokai/batch

What are we going to build?
------------------------------------------------------------

We have a ``products.jsonl`` file, with one product per line.
The job reads each product, cleans it, and writes the valid ones to another file.
Some lines must be left out, and we want to know which ones, and why.

.. literalinclude:: first-job/products.jsonl
   :language: text

This is a simple :doc:`item job </core-concepts/item-job>`: read, process, write.
The core library already knows how to read and write JSON Lines files,
so the only code you write is the business part: the processor.

Step 1: Process the products
------------------------------------------------------------

An :doc:`item processor </core-concepts/item-job/item-processor>` receives one item at a time,
and returns the item to write.
Our processor handles three cases, with a different way to skip a product for each of them:

* a discontinued product is normal to skip, so we use ``justSkip()``;
* a price that is not positive is suspicious, so we use ``withWarning()``;
* a release date that does not exist is an error, so we use ``onError()``.

Any other product is cleaned: the name is trimmed, and the price is converted to cents.

.. literalinclude:: first-job/import.php
   :language: php
   :lines: 26-57

The :doc:`error handling page </core-concepts/item-job/error-handling>` explains
what each way to skip leaves on the job execution.

Step 2: Assemble the job
------------------------------------------------------------

The `ItemJob <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/ItemJob.php>`__ assembles a reader, a processor and a writer.

* `JsonLinesReader <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Reader/Filesystem/JsonLinesReader.php>`__
  reads a file and decodes each line as JSON.
* `JsonLinesWriter <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Writer/Filesystem/JsonLinesWriter.php>`__
  encodes each item as JSON and writes it to a file.

Both need to know the path of their file.
Instead of hard coding it, they ask a
`JobExecutionParameterAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/JobExecutionParameterAccessor.php>`__
for the value of a parameter of the job execution.
We will provide these parameters when we launch the job.
Read more about them in :doc:`/core-concepts/job-parameter-accessor`.

The first argument is the batch size.
With 2, the writer receives the items 2 at a time, and the job execution is stored after each batch.

The last argument is a :doc:`job execution storage </core-concepts/job-execution-storage>`.
We will create it right away, as we will need it to read the result.
`FilesystemJobExecutionStorage <https://github.com/yokai-php/batch/blob/1.x/src/Storage/FilesystemJobExecutionStorage.php>`__
saves every job execution in a JSON file, in the directory you give it.

.. literalinclude:: first-job/import.php
   :language: php
   :lines: 59-75

.. note::
   | The script writes in the temporary directory of your system, so you can run it safely.
   | In your application, choose a directory that is not erased: this is where your job executions live.

Step 3: Create the launcher
------------------------------------------------------------

The job is ready, but nothing can run it yet.
That is the role of the :doc:`job launcher </core-concepts/job-launcher>`.
It needs to find your job by its name, and to create and store a job execution before the job runs.
All of this is explained in :doc:`/getting-started/standalone-library`.

.. literalinclude:: first-job/import.php
   :language: php
   :lines: 77-93

Then, launch the job by its name, with the parameters we need.

.. literalinclude:: first-job/import.php
   :language: php
   :lines: 95-98

``launch()`` returns once the job is finished, because
`SimpleJobLauncher <https://github.com/yokai-php/batch/blob/1.x/src/Launcher/SimpleJobLauncher.php>`__
runs the job in the same PHP process.

Step 4: Read the result
------------------------------------------------------------

What ``launch()`` returns is the :doc:`job execution </core-concepts/job-execution>`.
It tells you how the job went:

* the status: ``Completed`` here, even if some items were skipped;
  an exception thrown by the reader or the writer would have made it ``Failed``;
* the summary: counters left by the item job (``read``, ``processed``, ``skipped``, ``write``),
  ``errored``, because we used ``onError()``, and ``warnings``, the number of warnings;
* the warnings: one for the invalid price, and one for the invalid date.

.. literalinclude:: first-job/import.php
   :language: php
   :lines: 100-108

The job execution has also been stored.
This is what you would do from another script, or another day, knowing only the job name and the id of the execution.

.. literalinclude:: first-job/import.php
   :language: php
   :lines: 110-114

The complete script
------------------------------------------------------------

Put ``products.jsonl`` and the script below in the same directory, then run ``php import.php``.
The script expects the autoloader of Composer in ``vendor/autoload.php``.

.. literalinclude:: first-job/import.php
   :language: php

Running it prints the following.
The id of the execution changes every time.

.. code-block:: text

    Execution 6b1986520b269: Completed
      read = 6
      processed = 3
      skipped = 3
      warnings = 2
      errored = 1
      write = 3
    Warning: Product CAM-002 has an invalid price. (item 1)
    Warning: An error occurred. (item 3)
    Stored execution: Completed, 3 items written
    {"sku":"CAM-001","name":"Camcorder 4K","price_in_cents":49990,"released_on":"2024-03-15"}
    {"sku":"MIC-001","name":"Studio microphone","price_in_cents":21000,"released_on":"2024-09-20"}
    {"sku":"TRI-001","name":"Tripod","price_in_cents":5999,"released_on":"2021-01-10"}

Out of 6 products, 3 were written.
The 3 others were skipped:

* ``HDP-001`` is only counted as ``skipped``;
* ``CAM-002`` is counted as ``skipped`` and left a warning with our message;
* ``HDP-002`` is counted as ``skipped`` and ``errored``, and left a generic warning.
  The details of the exception are in the context of this warning.

.. note::
   | A line that is not valid JSON, or an empty line, is not skipped.
   | It is the reader that fails, and an exception thrown by the reader stops the job.

What next?
------------------------------------------------------------

.. seealso::
   | :doc:`How does an item job handle errors? </core-concepts/item-job/error-handling>`
   | :doc:`How do I write my own item job components? </core-concepts/item-job/custom-components>`
   | :doc:`How do I use the library with Symfony? </getting-started/with-symfony>`
   | :doc:`Which bridges can I install? </bridges>`
   | :doc:`Example: Before/After showcase </tutorials/example-before-after>`
