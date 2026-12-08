Bridge with ``league/flysystem``
============================================================

Refer to the `official documentation <https://flysystem.thephpleague.com>`__ on The League of Extraordinary Packages's website.

This bridge provides multiple filesystem manipulations to read/write files from any storage.


Copy files job
------------------------------------------------------------

| This job will copy one or multiple files from a filesystem to another.
| It must be provided with a ``JobParameterAccessorInterface`` which will be used to fetch the list of files to copy.

.. literalinclude:: league-flysystem/copy-files-job.php
   :language: php

.. seealso::
   | :doc:`What is an job? </core-concepts/job>`
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`


Move files job
------------------------------------------------------------

| This job will move one or multiple files from a filesystem to another.
| It must be provided with a ``JobParameterAccessorInterface`` which will be used to fetch the list of files to move.

.. literalinclude:: league-flysystem/move-files-job.php
   :language: php

.. seealso::
   | :doc:`What is an job? </core-concepts/job>`
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`


Delete files job
------------------------------------------------------------

| This job will delete one or multiple files from a filesystem.
| It must be provided with a ``JobParameterAccessorInterface`` which will be used to fetch the list of files to delete.

.. literalinclude:: league-flysystem/delete-files-job.php
   :language: php

.. seealso::
   | :doc:`What is an job? </core-concepts/job>`
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`


List files parameter accessor
------------------------------------------------------------

| This parameter accessor will list the files of a directory on a filesystem.
| It can be provided to any component expecting a list of files, like the jobs above.

.. literalinclude:: league-flysystem/list-files-parameter-accessor.php
   :language: php

.. seealso::
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`
