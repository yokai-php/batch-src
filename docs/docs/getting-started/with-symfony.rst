Getting started in a Symfony project
============================================================

This guide goes from an empty Symfony project to a job that was launched,
whose execution was stored, and that you can look at afterwards.

How do I install it?
------------------------------------------------------------

The easiest way is the
`symfony pack <https://github.com/yokai-php/batch-symfony-pack/blob/1.x/composer.json>`__.
It requires ``yokai/batch``, ``yokai/batch-symfony-console`` and ``yokai/batch-symfony-framework``:

.. code-block:: console

    composer require yokai/batch-symfony-pack

You can also require the packages one by one:

.. code-block:: console

    composer require yokai/batch yokai/batch-symfony-framework

.. note::
   ``yokai/batch`` and ``yokai/batch-symfony-framework`` are the only packages required.
   Without ``yokai/batch-symfony-console``, the bundle does not register the
   ``yokai:batch:run`` and ``yokai:batch:setup-storage`` commands used later in this guide.
   There are many other bridge packages you can install if you want to unlock more components.
   Have a look at the dedicated documentation: :doc:`bridges </bridges>`.

If the bundle is not registered in your application, add it:

.. code-block:: php

    <?php

    // config/bundles.php
    return [
        // ...
        Yokai\Batch\Bridge\Symfony\Framework\YokaiBatchBundle::class => ['all' => true],
    ];

Where are job executions stored?
------------------------------------------------------------

Every time a job is launched, a job execution is stored.
The bundle can configure 3 kinds of storage:

* ``filesystem``: one JSON file per job execution, in ``%kernel.project_dir%/var/batch`` (this is the default);
* ``dbal``: one row per job execution, with ``yokai/batch-doctrine-dbal``;
* ``service``: a storage of your own.

You do not have to configure anything to start with the filesystem.
To use another storage, set the ``storage`` key:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      storage: 'dbal://default'

Every storage option, and the DSN format, are described in
:doc:`the bridge documentation </bridges/symfony-framework>`.

How do I prepare the storage?
------------------------------------------------------------

Some storages need infrastructure before they can store anything.
This is what the ``yokai:batch:setup-storage`` command is for
(`SetupStorageCommand <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/SetupStorageCommand.php>`__):

.. code-block:: console

    bin/console yokai:batch:setup-storage

What it does depends on the configured storage:

* ``dbal``: it compares your database with the expected schema,
  and runs the queries needed to create or update the table
  (``yokai_batch_job_execution`` unless you configured another ``table``);
* ``filesystem``: nothing, the command only tells you that the storage does not support setup;
* ``service``: it depends on your service.
  The storage is set up only if it implements
  `SetupableJobExecutionStorageInterface <https://github.com/yokai-php/batch/blob/1.x/src/Storage/SetupableJobExecutionStorageInterface.php>`__.

In every case the command exits with a success code.

How do I write a job?
------------------------------------------------------------

Creating the job class
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

.. literalinclude:: with-symfony/import-job.php
   :language: php

The `AsJob <https://github.com/yokai-php/batch-symfony-framework/blob/1.x/src/Attribute/AsJob.php>`__
attribute registers the class as a job, named ``import``.
The name is kept in a constant, so the code launching the job can read it.

.. hint::
   The name is optional: without it, the service id is used, and in that case, the service id is the FQCN.

.. seealso::
   | :doc:`What is a job? </core-concepts/job>`

Registering the job as a service
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

We need to provide the library with all the implemented jobs we have.
We will be using Symfony's dependency injection system for that.

As Symfony supports registering all classes in ``src/`` as a service, we
can leverage this behavior to register all jobs in ``src/``.
With autoconfiguration enabled, which is the default, every class with the ``#[AsJob]`` attribute is registered as a job:

.. code-block:: yaml

    # config/services.yaml
    services:
      _defaults:
        autowire: true
        autoconfigure: true

      App\:
        resource: '../src/'

.. note::
   In a Symfony project, we will prefer using one class per job, because service discovery is so easy to use.
   But also because it will be far easier to configure your job using PHP than any other format.
   For example, there are components that require a ``Closure``, in their constructors.
   But keep in mind you can register your jobs with any other format of your choice.

.. seealso::
   | :doc:`Other ways to register and name jobs </best-practices/naming-jobs>`

How do I launch a job?
------------------------------------------------------------

From a controller or a service
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Inject the ``JobLauncherInterface``, then launch the job with its name and its parameters:

.. literalinclude:: with-symfony/import-controller.php
   :language: php

The returned ``JobExecution`` carries the id you need to find this execution later.

.. hint::
   Depending on the bundle configuration, you might be injecting different implementations of ``JobLauncherInterface``.
   By default, the job is executed right away, in the same PHP process.
   Have a look at the complete documentation: :doc:`/bridges/symfony-framework`.

From the command line
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The ``yokai:batch:run`` command
(`RunJobCommand <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/RunJobCommand.php>`__)
executes a job in the current PHP process, whatever launcher you configured:

.. code-block:: console

    bin/console yokai:batch:run import
    bin/console yokai:batch:run import '{"path":"/path/to/file/to/import"}'

``job``
   The name of the job to run (required).

``configuration``
   The job parameters, as a JSON object (optional).

The command has no option of its own, only the ones every Symfony command has.
For instance, ``-v`` also prints the warnings and the traces of the failures.

The exit code tells how the execution went:

* ``0``: the job is completed, without any warning;
* ``2``: the job is completed, but with warnings;
* ``1``: the job is not completed, the failures are printed.

Can I give parameters to every job?
------------------------------------------------------------

Instead of passing the same parameters at every launch, you can configure defaults,
for all jobs or for a single job:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      parameters:
        global:
          locale: fr
        per_job:
          import:
            path: /path/to/file/to/import

A parameter given when launching the job takes precedence over a configured default.

How do I find the execution?
------------------------------------------------------------

The job execution is stored before the job runs, and stored again when the job ends.
With the default storage, you will find it in ``var/batch/{job name}/{execution id}.json``.

The bundle also ships a user interface, disabled by default, listing job executions and showing
their details, failures, warnings and logs.
Once enabled, an execution lives at ``/jobs/{job name}/{execution id}``, and the list at ``/jobs``.
Enabling it, importing the routes and securing it are described in the
:doc:`user interface section </bridges/symfony-framework>` of the bridge documentation.
