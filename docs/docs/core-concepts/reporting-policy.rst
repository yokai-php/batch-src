Reporting policy
============================================================

What happens to the warnings of a job execution?
------------------------------------------------------------

Items skipped by an :doc:`item job </core-concepts/item-job/error-handling>`,
rows that a reader cannot read, records that a writer updates twice:
each of them leaves a `Warning <https://github.com/yokai-php/batch/blob/1.x/src/Warning.php>`__
on the :doc:`job execution </core-concepts/job-execution>`.
A job may leave thousands of warnings: keeping every one of them in full would use more and more memory,
and make the job execution heavier to store after each batch.

So the job execution counts every warning, and asks its reporting policy how much of it to keep,
depending on its rank (the 1st warning of the job execution, the 2nd...).
There are three levels of
`Detail <https://github.com/yokai-php/batch/blob/1.x/src/Reporting/Detail.php>`__:

``Detail::Full``
   The warning is kept with its context.
``Detail::Reduced``
   The warning is kept, but every value of its context is a scalar:
   an array (the cells of a row, a list of violations...) is replaced by its representation, a short JSON string,
   and a string is truncated to 1,024 bytes. The trace of an exception follows thresholds of its own (see below).
``Detail::None``
   The warning is only counted.

Whatever the detail, a warning never keeps an object nor a resource: each is replaced by its representation.
A Doctrine entity is not kept alive by a warning, even after the entity manager is cleared.

Every warning, kept or not, is counted:

* ``JobExecution::getWarnings()`` returns the warnings that were kept;
* ``JobExecution::countWarnings()`` returns the number of warnings added to the job execution,
  also stored in its summary, under the ``warnings`` key;
* ``getAllWarnings()`` and ``countAllWarnings()`` do the same with the child executions.

The warnings returned are copies of the warnings added, built as the policy decides.
The ``warnings`` key of the summary is reserved: do not use it for anything else.

What happens to its failures?
------------------------------------------------------------

An exception that stops the job leaves a `Failure <https://github.com/yokai-php/batch/blob/1.x/src/Failure.php>`__
on the job execution. Some jobs go on after an error, and add a failure each time:
the jobs of the :doc:`Flysystem bridge </bridges/league-flysystem>` add one for every file they cannot copy, move or delete.

Failures follow the same principle as warnings, with thresholds of their own:

``Detail::Full``
   The failure is kept with the whole trace of the exception.
``Detail::Reduced``
   The failure is kept, but its message and its parameters are truncated to 1,024 bytes, and its trace is reduced.
``Detail::None``
   The failure is only counted. Its message is still logged.

The exception that stopped the job is always kept in full, whatever the policy and the number of failures before it:
it tells why the job stopped.

``getFailures()``, ``countFailures()``, ``getAllFailures()`` and ``countAllFailures()`` work as for warnings,
and the number of failures is stored in the summary, under the ``failures`` key, which is reserved too.

What is kept by default?
------------------------------------------------------------

The default policy is ``TieredReportingPolicy::default()``:

* warnings: none is kept in full, the first 1,000 are reduced, the following ones are only counted;
* failures: the first 10 are kept in full, the following ones are reduced up to the 100th, then only counted;
* traces of the exceptions of ``SkipItemException::onError()``: the first 10 are kept whole,
  the following ones are reduced to their first 10 lines up to the 1,000th error, then not kept.

Take an import of 200,000 products, where one product in ten has an invalid email,
and is skipped with ``SkipItemException::onError()``:

* the summary counts the 20,000 products in ``skipped`` and ``errored``, and the 20,000 warnings in ``warnings``;
* the first 1,000 warnings are kept, with the index of the product, its representation, and the exception;
* the first 10 of them have the whole trace of the exception, the next ones its first 10 lines;
* the 19,000 other warnings are only counted.

The memory used by warnings stays the same, whether 2,000 or 200,000 products are invalid.

How is a skipped item represented?
------------------------------------------------------------

A warning about a skipped item keeps the index of the item in the reader (``itemIndex``),
and a scalar representation of the item (``item``).
By default, it is built by
`ScalarRepresentation <https://github.com/yokai-php/batch/blob/1.x/src/Reporting/ScalarRepresentation.php>`__:

* ``null``, booleans, integers and floats are kept as is;
* a string is kept, truncated to 256 bytes;
* an array, or a ``JsonSerializable`` object, is encoded in JSON, truncated to 1,024 bytes,
  the objects it contains being replaced by their own representation;
* a date is formatted (``2026-12-12T10:00:00+01:00``), a backed enum is replaced by its value,
  another enum by its name (``Suit::Hearts``);
* a ``Stringable`` object is cast to string, truncated to 256 bytes;
* any other object, or a resource, is replaced by its type, ``App\Entity\Product`` for instance:
  its properties are never read.

An object that throws while it is cast to string or serialized in JSON is replaced by its type:
representing an item never fails the job.

Invalid UTF-8 characters are replaced, and a string is never cut in the middle of a character.
The same representation replaces arrays, objects and resources elsewhere in the context of a warning.

How do I change what is kept?
------------------------------------------------------------

Build a
`TieredReportingPolicy <https://github.com/yokai-php/batch/blob/1.x/src/Reporting/TieredReportingPolicy.php>`__
with your own thresholds: each threshold is the rank of the last warning (or failure, or trace) kept with this detail.
Beyond the last threshold, warnings and failures are only counted, and traces are not kept.
You can also change the number of lines of a reduced trace, and how a skipped item is represented.

Then give it to the ``JobExecutionFactory``, for all jobs, or for some jobs only:

.. literalinclude:: reporting-policy/tiered-policy.php
   :language: php

The child executions of a :doc:`job with children </core-concepts/job-with-children>`
use the policy of their root execution.
With the Symfony bundle, configure the thresholds instead:
see :ref:`how to configure what is kept <symfony-reporting>`.

``TieredReportingPolicy::unbounded()`` keeps every warning, every failure and every trace in full, close to what was kept before 1.0
(objects and resources are still replaced by their representation): use it only for jobs with few warnings and failures.
For anything else, implement
`ReportingPolicyInterface <https://github.com/yokai-php/batch/blob/1.x/src/Reporting/ReportingPolicyInterface.php>`__.

.. note::
   ``JobExecution::createRoot()`` also accepts a reporting policy, ``TieredReportingPolicy::default()`` when none is given.
   A job execution read from a storage has the default policy:
   the ``JobExecutionAccessor``, used by the launchers to execute a job execution that was stored beforehand,
   gives it the policy of its job.

How do I keep my own warnings bounded?
------------------------------------------------------------

Any warning added with ``JobExecution::addWarning()`` follows the policy: there is nothing to do.
In a :ref:`skip cause of your own <custom-skip-cause>`, use ``JobExecution::describeSkippedItem()``
to build the context of the warning: it returns the index of the item and its representation,
and only builds the representation when the warning is to be kept.

A custom storage must put the warnings back with ``JobExecution::restoreWarning()``,
and the failures with ``JobExecution::restoreFailure()``, when it reads a job execution:
unlike ``addWarning()`` and ``addFailure()``, they do not count, change nor log anything.
The number of warnings and of failures is restored with the summary.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`How does an item job handle errors? </core-concepts/item-job/error-handling>`
