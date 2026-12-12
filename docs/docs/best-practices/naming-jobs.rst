Naming Jobs
============================================================

    | *There are only two hard things in Computer Science: cache invalidation and naming things.*
    | -- Phil Karlton


Within the library, ``Jobs`` are identified with a ``name``, inside the ``JobRegistry``.
A name is a simple ``string``, with the only requirement that every job must have a unique one.


Decide on a convention
------------------------------------------------------------

There is no specific recommendation, you can use whichever notation you prefer, such as:

* ``ImportUser``
* ``import_user``
* ``import.user``
* or any other format

However, we strongly recommend that you choose a convention and adhere to it consistently.


In a Symfony project
------------------------------------------------------------

Because of the way the framework works, ``Jobs`` must be registered as services.
All services tagged with ``yokai_batch.job`` are collected in a ``CompilerPass``, and provided to the ``JobRegistry``.
If two jobs are registered under the same name, the container compilation fails.

With the ``#[AsJob]`` attribute
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The recommended way is to add the
`AsJob <https://github.com/yokai-php/batch-symfony-framework/blob/1.x/src/Attribute/AsJob.php>`__
attribute to your jobs.
With autoconfiguration enabled (the default in a Symfony project), it registers the class as a job, under the given name.
Keep the name in a constant of the class: the code launching the job reads it from there,
for instance ``$jobLauncher->launch(ImportUserJob::NAME)``.

.. literalinclude:: naming-jobs/symfony-attribute.php
   :language: php

The name is optional: without it, the job is named after its service ID (usually the FQCN).

.. note::
   The attribute is not inherited: it must be set on every job class.
   To register every class extending a parent class, or implementing an interface,
   add ``#[AutoconfigureTag('yokai_batch.job')]`` to that parent class or interface instead.
   These jobs are then named after their service ID.

With a tag
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

You can manually tag your jobs and specify the job name within the tag:

.. literalinclude:: naming-jobs/symfony-manual-tag.php
   :language: php

A name given in a tag takes precedence over the name of the ``#[AsJob]`` attribute.

Alternatively, you can autoconfigure all services implementing ``JobInterface`` to be tagged.
In this case, the job name will be the service ID (usually the FQCN):

.. literalinclude:: naming-jobs/symfony-autowire-tag.yaml
   :language: yaml

A job that also has a name, from the ``#[AsJob]`` attribute or from another tag, is registered once, under that name:
its service ID is not a name of the job.
