Bridge with ``league/flysystem``
============================================================

Refer to the `official documentation <https://flysystem.thephpleague.com>`__ on The League of Extraordinary Packages's website.

This bridge provides multiple filesystem manipulations to read/write files from any storage.


Copy files job
------------------------------------------------------------

This job will copy one or multiple files from a filesystem to another.
It must be provided with a ``JobParameterAccessorInterface`` which will be used to fetch the list of files to copy.

.. literalinclude:: league-flysystem/copy-files-job.php
   :language: php

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`


Move files job
------------------------------------------------------------

This job will move one or multiple files from a filesystem to another.
It must be provided with a ``JobParameterAccessorInterface`` which will be used to fetch the list of files to move.

.. literalinclude:: league-flysystem/move-files-job.php
   :language: php

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`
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


When a file cannot be copied, moved or deleted
------------------------------------------------------------

| The job adds a failure to the job execution, and goes on with the next file.
| The message of the failure names the file, followed by the message of the Flysystem exception:
  ``Unable to read file "inbox/orders.csv" from filesystem. Unable to read file from location: inbox/orders.csv.``.
  When the copy or the move fails as a whole, it names the source and the destination.
| This message is the only line the job logs about this file (see
  :ref:`what is in the logs of a job execution <job-execution-logs>`).
  The files are also kept in the parameters of the failure (``{file}``, or ``{source}`` and ``{destination}``),
  next to the class and the trace of the exception.


List files parameter accessor
------------------------------------------------------------

| This parameter accessor will list the files of a directory on a filesystem.
| It can be provided to any component expecting a list of files, like the jobs above.

.. literalinclude:: league-flysystem/list-files-parameter-accessor.php
   :language: php

.. seealso::
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`


File found scheduler
------------------------------------------------------------

| This scheduler launches a job when a file exists on a filesystem.
| It is used with the job that triggers scheduled jobs, which must be launched regularly.

.. literalinclude:: ../core-concepts/scheduling/file-found-scheduler.php
   :language: php

| When the filesystem cannot tell whether the file exists, no job is launched, and a failure naming the location
  is added to the job execution of the trigger, as for the jobs above.

.. seealso::
   | :doc:`How do I launch jobs on a schedule or on a condition? </core-concepts/scheduling>`


Working with files on a remote filesystem
------------------------------------------------------------

| File readers and writers (JSON Lines, fixed column size, :doc:`OpenSpout </bridges/openspout>`, ...)
  are working with files on the local filesystem.
| To work with files on a remote filesystem (S3, SFTP, ...), you can copy these files to the local filesystem
  before reading them, or move them to the remote filesystem after writing them,
  using a :doc:`job with children </core-concepts/job-with-children>`.

| The ``{id}`` variable of the ``ReplaceWithVariablesParameterAccessor`` is replaced with the job execution id
  (shared by all children), so every execution works in its own directory.

**Import files dropped in the inbox of a remote filesystem:**

.. literalinclude:: league-flysystem/remote-import.php
   :language: php

| Files are first moved to a directory dedicated to the execution on the remote filesystem,
  so that files arriving during the import are left for the next execution.
| If a child job fails, the next children are not executed: files are left on the remote filesystem,
  in the directory of the execution.

**Export a file to the outbox of a remote filesystem:**

.. literalinclude:: league-flysystem/remote-export.php
   :language: php

.. seealso::
   | :doc:`When does a job execution hierarchy is created? </core-concepts/job-with-children>`
   | :doc:`How do I access parameters of a job? </core-concepts/job-parameter-accessor>`
