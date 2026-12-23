Bridge with ``symfony/validator``
============================================================

Refer to the `official documentation <https://symfony.com/doc/current/validation.html>`__ on Symfony's website.

This bridge provides a way to skip invalid items in batch job execution.


Skip invalid item processor
------------------------------------------------------------

This item processor will validate each item, and throws an exception if at least one violation is raised.
The exception is caught by ``ItemJob``, causing the item to be skipped.

.. literalinclude:: symfony-validator/skip-invalid-item.php
   :language: php

The skip cause is a
`SkipItemOnViolations <https://github.com/yokai-php/batch-symfony-validator/blob/1.x/src/SkipItemOnViolations.php>`__.
When the item job reports it:

* the ``invalid`` counter of the summary is incremented, in addition to the ``skipped`` one;
* a warning ``Violations were detected by validator.`` is added to the job execution.
  Its context contains ``itemIndex``, ``item`` (a scalar representation of the item), and ``violations``:
  one line per violation, with the property path, the message and the invalid value.
  With the default :doc:`reporting policy </core-concepts/reporting-policy>`, the context is reduced:
  ``violations`` is a JSON string of these lines, truncated to 1,024 bytes.

.. seealso::
   | :doc:`What is an item processor? </core-concepts/item-job/item-processor>`
   | :doc:`How does an item job handle errors? </core-concepts/item-job/error-handling>`
