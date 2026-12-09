What is an item processor?
============================================================

The item processor is used by the item job to transform every read item.

It can be any class implementing
`ItemProcessorInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/ItemProcessorInterface.php>`__.

What types of item processors exist?
------------------------------------------------------------

**Built-in item processors:**

* `ArrayMapProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Processor/ArrayMapProcessor.php>`__:
  apply a callback to each element of array items.
* `CallbackProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Processor/CallbackProcessor.php>`__:
  use a callback to transform each item.
* `ChainProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Processor/ChainProcessor.php>`__:
  chain transformation of multiple item processors, one after the other.
* `FilterUniqueProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Processor/FilterUniqueProcessor.php>`__:
  assign an identifier to each item, and skip already encountered items.
* `NullProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Processor/NullProcessor.php>`__:
  perform no transformation on items.
* `RoutingProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Processor/RoutingProcessor.php>`__:
  route processing to different processor based on your logic.

**Item processors from bridges:**

* From ``symfony/validator`` bridge:

  * `SkipInvalidItemProcessor <https://github.com/yokai-php/batch-symfony-validator/blob/1.x/src/SkipInvalidItemProcessor.php>`__:
    validate item and throw exception if invalid that will cause item to be skipped.

* From ``symfony/serializer`` bridge:

  * `DenormalizeItemProcessor <https://github.com/yokai-php/batch-symfony-serializer/blob/1.x/src/DenormalizeItemProcessor.php>`__:
    denormalize each item.
  * `NormalizeItemProcessor <https://github.com/yokai-php/batch-symfony-serializer/blob/1.x/src/NormalizeItemProcessor.php>`__:
    normalize each item.

**Item processors for testing purpose:**

* `TestDebugProcessor <https://github.com/yokai-php/batch/blob/1.x/src/Test/Job/Item/Processor/TestDebugProcessor.php>`__:
  dummy item processor that you can use in your unit tests.

How do I skip an item, or write many items for one?
------------------------------------------------------------

An item processor can throw a
`SkipItemException <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/Exception/SkipItemException.php>`__
to leave an item out of the writing.
See :doc:`how an item job handles errors </core-concepts/item-job/error-handling>`.

It can also return an
`ExpandProcessedItem <https://github.com/yokai-php/batch/blob/1.x/src/Job/Item/ExpandProcessedItem.php>`__
to write many items for the one it received.
See :ref:`how to write many items for one item read <expand-processed-item>`.

.. seealso::
   | :doc:`What is an item job? </core-concepts/item-job>`
   | :doc:`How does an item job handle errors? </core-concepts/item-job/error-handling>`
   | :doc:`How do I write my own item job components? </core-concepts/item-job/custom-components>`
