Job parameter accessor
============================================================

When a job (or a component within a job) can be working with a parameterized value, it can rely on a
`JobParameterAccessorInterface <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/JobParameterAccessorInterface.php>`__
instance to retrieve that value.

.. literalinclude:: job-parameter-accessor/job-with-parameter.php
   :language: php

What types of parameter accessors exist?
------------------------------------------------------------

**Built-in parameter accessors:**

* `ChainParameterAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/ChainParameterAccessor.php>`__:
  try multiple parameter accessors, the first that is not failing is used.
* `ClosestJobExecutionAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/ClosestJobExecutionAccessor.php>`__:
  try another parameter accessor on each job execution in hierarchy, until not failed.
* `DefaultParameterAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/DefaultParameterAccessor.php>`__:
  try accessing parameter using another parameter accessor, use default value if failed.
* `JobExecutionParameterAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/JobExecutionParameterAccessor.php>`__:
  extract value from job execution’s `parameters <https://github.com/yokai-php/batch/blob/1.x/src/JobParameters.php>`__.
* `JobExecutionSummaryAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/JobExecutionSummaryAccessor.php>`__:
  extract value from job execution’s `summary <https://github.com/yokai-php/batch/blob/1.x/src/Summary.php>`__.
* `ParentJobExecutionAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/ParentJobExecutionAccessor.php>`__:
  use another parameter accessor on job execution’s parent execution.
* `ReplaceWithVariablesParameterAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/ReplaceWithVariablesParameterAccessor.php>`__:
  use another parameter accessor to get string value, and replace variables before returning
  (``{job}``, ``{id}``, ``{date}`` the start time of the job execution, or the current time of the clock, ``{seed}``).
* `RootJobExecutionAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/RootJobExecutionAccessor.php>`__:
  use another parameter accessor on job execution’s root execution.
* `SiblingJobExecutionAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/SiblingJobExecutionAccessor.php>`__:
  use another parameter accessor on job execution’s sibling execution.
* `StaticValueParameterAccessor <https://github.com/yokai-php/batch/blob/1.x/src/Job/Parameters/StaticValueParameterAccessor.php>`__:
  use static value provided at construction.

**Parameter accessors from bridges:**

* From ``league/flysystem`` bridge:

  * `ListFilesParameterAccessor <https://github.com/yokai-php/batch-league-flysystem/blob/1.x/src/Job/Parameters/ListFilesParameterAccessor.php>`__:
    list the files of a directory on a filesystem.

* From ``symfony/framework-bundle`` bridge:

  * `ContainerParameterAccessor <https://github.com/yokai-php/batch-symfony-framework/blob/1.x/src/ContainerParameterAccessor.php>`__:
    use a parameter from Symfony’s container.

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`
   | :doc:`When is a job execution hierarchy created? </core-concepts/job-with-children>`
   | :doc:`What is a job execution? </core-concepts/job-execution>`
