Bridge with ``doctrine/dbal``
============================================================

Refer to the `official documentation <https://www.doctrine-project.org/projects/dbal.html>`__ on Doctrine's website.

This bridge provides SQL database querying mechanisms, whenever you need to read/write from it.
Along with the ability to store your ``JobExecution`` in an SQL database.


Store JobExecution objects in an SQL database
------------------------------------------------------------

.. literalinclude:: doctrine-dbal/job-execution-storage.php
   :language: php

.. seealso::
   | :doc:`What is a job execution storage? </core-concepts/job-execution-storage>`


Read from a paginated SQL query
------------------------------------------------------------

The reader will yield each row fetched by an SQL query, one at a time, as an associative array.
The provided SQL query MUST include {limit} and {offset} placeholders to function correctly.
The limit and offset will be used to execute the query as many times as needed.

.. literalinclude:: doctrine-dbal/offset-reader.php
   :language: php

.. warning::
   Due to the nature of `SQL offset <https://hackernoon.com/dont-offset-your-sql-querys-performance>`__,
   if the total result set is very large, consider using a cursor-based query instead.


.. seealso::
   | :doc:`What is an item reader? </core-concepts/item-job/item-reader>`


Read from a cursored SQL query
------------------------------------------------------------

The reader will yield each row fetched by an SQL query, one at a time, as an associative array.
The provided SQL query MUST include {after} and {limit} placeholders to function correctly.
The after and limit will be used to execute the query as many times as needed.

.. literalinclude:: doctrine-dbal/cursor-reader.php
   :language: php

The {after} placeholder is bound as a query parameter:
first with the ``start`` value, then with the ``column`` value of the last row read.
It works with any column type: numbers, texts or dates.
The ``start`` value is an ``int``, a ``float``, a ``string`` or a ``DateTimeInterface``,
the latter being formatted with the date time format of the database platform:
without time zone, and usually without fraction of second.
Give a ``DateTimeInterface`` in the time zone of the database, at the second.

.. warning::
   Never quote the {after} placeholder: write ``created_at > {after}``, not ``created_at > '{after}'``.
   The reader refuses a quoted {after} placeholder.

   If the ``column`` value of the last row read does not change from a page to the next one,
   the query does not filter on {after} (in a comment, or in a string, for instance),
   and the reader throws an exception instead of reading the same rows forever.

.. note::
   As the query is executed with a parameter, Doctrine parses it to find the parameter.
   A ``?`` that is not a parameter, like the PostgreSQL JSON operator, must be written ``??``.

.. seealso::
   | :doc:`What is an item reader? </core-concepts/item-job/item-reader>`


Write items using inserts in an SQL table
------------------------------------------------------------

The writer will insert each item into the same SQL table.
It expects that items are associative arrays.
Each batch of items is written in a transaction: every row of the batch is inserted, or none.

.. literalinclude:: doctrine-dbal/insert-writer.php
   :language: php

.. warning::
   When a transaction is already active on the connection, the writer writes in it, without savepoint:
   if writing fails, the rows of the batch already inserted are rolled back only if you roll back your transaction.
   The same goes for a connection that is not in auto-commit mode: committing is up to you.
   On tables that do not support transactions (like MySQL MyISAM tables), the batch is not atomic.
   The transaction can be disabled with ``transactional: false``.

.. seealso::
   | :doc:`What is an item writer? </core-concepts/item-job/item-writer>`


Write items using upsert in an SQL table
------------------------------------------------------------

The writer will insert or update each item in an SQL table, with the item determining the behavior.
It expects that items are DoctrineDBALUpsert objects.
Each batch of items is written in a transaction: every item of the batch is written, or none.

.. literalinclude:: doctrine-dbal/upsert-writer.php
   :language: php

.. warning::
   When a transaction is already active on the connection, the writer writes in it, without savepoint:
   if writing fails, the items of the batch already written are rolled back only if you roll back your transaction.
   The same goes for a connection that is not in auto-commit mode: committing is up to you.
   On tables that do not support transactions (like MySQL MyISAM tables), the batch is not atomic.
   The transaction can be disabled with ``transactional: false``.

Typically, this writer requires an ItemProcessorInterface to transform items into DoctrineDBALUpsert objects.
These objects should contain:

* The table where the record should be inserted or updated
* All the data to insert or update
* A field and value that will be used to identify the record to update (when applicable)

.. literalinclude:: doctrine-dbal/upsert-writer-example.php
   :language: php

.. seealso::
   | :doc:`What is an item writer? </core-concepts/item-job/item-writer>`
