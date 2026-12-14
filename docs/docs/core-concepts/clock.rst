Clock
============================================================

Where do the dates of a job execution come from?
------------------------------------------------------------

Every date set by the library comes from a `PSR-20 <https://www.php-fig.org/psr/psr-20/>`__ clock:
an implementation of ``Psr\Clock\ClockInterface``, which has a single method, ``now()``.

* the ``JobExecutionFactory`` sets the date when the :doc:`job execution </core-concepts/job-execution>` was launched;
* the ``JobExecutor`` sets its start time and its end time, and logs its duration;
* the ``InMemoryJobExecutionLogger`` writes the date of every log line, in the default timezone of PHP;
* the ``TimeScheduler`` and the ``{date}`` variable of the ``ReplaceWithVariablesParameterAccessor``
  use the current time when the job execution has not started.

These classes, and the ones that build them, require a clock in their constructor.
The library never reads the time of the system behind your back.

The clock gives the instant, the dates are set in the default timezone of PHP, whatever the timezone of the clock.
Storages that write dates without their timezone (Doctrine DBAL) read them back in this same timezone.

Which clock should I use?
------------------------------------------------------------

* `SystemClock <https://github.com/yokai-php/batch/blob/1.x/src/Clock/SystemClock.php>`__
  returns the current time of the system, in the default timezone of PHP.
  Use it when your application has no clock of its own.
* Any other `PSR-20 implementation <https://packagist.org/providers/psr/clock-implementation>`__ works,
  ``symfony/clock`` for instance.

How do I control the dates in my tests?
------------------------------------------------------------

`FrozenClock <https://github.com/yokai-php/batch/blob/1.x/src/Test/Clock/FrozenClock.php>`__
always returns the date you gave it.
``set()`` freezes it at another date, and ``advance()`` moves it forward by an
`ISO 8601 duration <https://www.php.net/manual/en/dateinterval.construct.php>`__,
for instance ``PT5S`` for 5 seconds.

.. literalinclude:: clock/frozen-clock-test.php
   :language: php

How long did a job execution last?
------------------------------------------------------------

``JobExecution::getDuration()`` returns the interval between the start time and the end time.
It is ``null`` until the job execution has ended: it does not read the current time.
For a job execution that is still running, ask the clock: ``$execution->getStartTime()?->diff($clock->now())``.

Which clock does the Symfony bundle use?
------------------------------------------------------------

The :doc:`Symfony Framework bridge </bridges/symfony-framework>` uses the clock of your application when there is one:
the ``clock`` service, or else the ``Psr\Clock\ClockInterface`` service.
Otherwise, it uses a ``SystemClock``.
To give the bundle a clock of its own, define the ``yokai_batch.clock`` service (or alias) yourself.

The clock used by the bundle is the ``yokai_batch.clock`` service.
Inject it in the components you build yourself, a ``TimeScheduler`` for instance:
see :doc:`how to launch jobs on a schedule </core-concepts/scheduling>`.

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`How do I test my jobs? </best-practices/testing>`
