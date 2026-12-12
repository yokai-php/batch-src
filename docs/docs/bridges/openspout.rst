Bridge with ``openspout/openspout``
============================================================

Refer to the `official documentation <https://github.com/openspout/openspout>`__ on GitHub.

This bridge provides ways to read/write from/to CSV/ODS/XLSX files.

It supports both ``openspout/openspout`` 4.x and 5.x.
The examples below are written for 5.x, the 4.x equivalent is given in comments when it differs.


Item reader
------------------------------------------------------------

The `FlatFileReader <https://github.com/yokai-php/batch-openspout/blob/1.x/src/Reader/FlatFileReader.php>`__ is a reader
that will read from CSV/ODS/XLSX file and return each line as an array.

The index of each item is the rank of its row among the non-empty rows of the sheet, header included,
starting at 1, as in the warnings of the reader.
When the sheet has no empty row, it is the row number: a warning about an item skipped by your item processor
tells the row to look at in the file.
OpenSpout skips empty rows, so after an empty row, the index is lower than the row number.
When you read several sheets, an index is found once per sheet.

.. literalinclude:: openspout/flat-file-reader-xlsx.php
   :language: php

.. literalinclude:: openspout/flat-file-reader-csv.php
   :language: php

.. literalinclude:: openspout/flat-file-reader-ods.php
   :language: php

.. seealso::
   | :doc:`What is an item reader? </core-concepts/item-job/item-reader>`


Item writer
------------------------------------------------------------

The `FlatFileWriter <https://github.com/yokai-php/batch-openspout/blob/1.x/src/Writer/FlatFileWriter.php>`__ is a writer
that will write to CSV/ODS/XLSX file and each item will be written on its own line.

.. literalinclude:: openspout/flat-file-writer-xlsx.php
   :language: php

.. literalinclude:: openspout/flat-file-writer-csv.php
   :language: php

.. literalinclude:: openspout/flat-file-writer-ods.php
   :language: php

How do I write items to different sheets?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Wrap the item in a
`WriteToSheetItem <https://github.com/yokai-php/batch-openspout/blob/1.x/src/Writer/WriteToSheetItem.php>`__,
usually from your :doc:`item processor </core-concepts/item-job/item-processor>`.
It holds the name of the sheet, and the row to write to it.
There are two static constructors:

* ``WriteToSheetItem::array($sheet, $values, $style)``: the row is built from a list of values,
  the optional style is applied to each cell;
* ``WriteToSheetItem::row($sheet, $row)``: you provide the OpenSpout ``Row``.

.. literalinclude:: openspout/flat-file-writer-sheets.php
   :language: php

Items that are not a ``WriteToSheetItem`` are written to the default sheet.
You can mix both in the same job.

How are the sheets created?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

* The file always starts with one sheet, the default sheet.
  It is named after the ``defaultSheet`` argument of the writer, or keeps the name given by OpenSpout.
* When an item targets a sheet that does not exist, it is added at the end of the file, with that name.
  So the sheets are ordered as the default one first, then in order of the first item written to each.
  This is true even if the default sheet remains empty.
* The sheet is searched by its exact name, so ``Shoes`` and ``shoes`` are two different sheets.

What about the header line?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The ``headers`` of the writer are written once, before the first item, in the default sheet.
The sheets added by a ``WriteToSheetItem`` have no header line.
If you need one, send it as the first item of each sheet.

Which formats support sheets?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Sheets are available for XLSX and ODS files.
A CSV file has no sheet: the sheet of every ``WriteToSheetItem`` is ignored,
and all the rows are written one after the other in the same file.


What happens to the file when the job fails?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The writer closes the file whatever the outcome of the job, so an XLSX or ODS file is always a valid one.
When the job does not complete, the file is kept by default, with the rows written so far:
it may look complete, check the status of the job before using it.
The ``onFailure`` and ``temporarySuffix`` arguments of the writer change this behavior,
see :ref:`what happens to the files of a failed job <partial-output>`.

.. seealso::
   | :doc:`What is an item writer? </core-concepts/item-job/item-writer>`
