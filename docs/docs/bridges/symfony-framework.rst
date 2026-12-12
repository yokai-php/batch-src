Bridge with ``symfony/framework-bundle``
============================================================

Refer to the `official documentation <https://symfony.com/doc/current/index.html>`__ on Symfony's website.

This bridge provides library configuration, and services registering in a Symfony framework project.


Configure the Job launcher(s)
------------------------------------------------------------

You can use many different job launchers in your application,
you will be able to register these using configuration:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      launcher:
        default: simple
        launchers:
          simple: ...
          async: ...

.. note::
   If you do not configure anything here, you will be using the
   `SimpleJobLauncher <https://github.com/yokai-php/batch/blob/1.x/src/Launcher/SimpleJobLauncher.php>`__.

The ``default`` job launcher must reference a launcher name, defined in the ``launchers`` list.
The ``default`` job launcher will be the autowired instance of job launcher when you ask for one.
All ``launchers`` will be registered as a service, and an autowire named alias will be configured for it.
Use the ``#[Target]`` attribute with ``{name}JobLauncher`` to inject one of them
(relying on the argument name only is deprecated since Symfony 8.1).
For instance, in the example below, you will be able to register all these launchers like this:

.. literalinclude:: symfony-framework/job-launcher-usage.php
   :language: php

All ``launchers`` are configured using a DSN, every scheme has its own associated factory:

* ``simple://simple``: a `SimpleJobLauncher <https://github.com/yokai-php/batch/blob/1.x/src/Launcher/SimpleJobLauncher.php>`__, no configuration allowed
* ``messenger://messenger``: a `DispatchMessageJobLauncher <https://github.com/yokai-php/batch-symfony-messenger/blob/1.x/src/DispatchMessageJobLauncher.php>`__, no configuration allowed
* ``console://console``: a `RunCommandJobLauncher <https://github.com/yokai-php/batch-symfony-console/blob/1.x/src/RunCommandJobLauncher.php>`__, configurable options:

  * ``log``: the filename where command output will be redirected (defaults to ``batch_execute.log``)

* ``service://service``: pointing to a service of your choice, configurable options:

  * ``service``: the id of the service to use (required, an exception will be thrown otherwise)


You might define multiple job launchers, and will want to configure the relation between job and launcher.
For instance, you might prefer running some jobs with an async job launcher, but not all.
You can configure this routing like the following:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      launcher:
        default: simple
        launchers:
          simple: simple://simple
          console: console://console
        routing:
          export_job_name: simple
          import_job_name: console

.. note::
   It is not required to configure every single job in the ``routing``.
   The ``default`` will be the fallback for all jobs you did not configure in the ``routing``.

.. note::
   If you configure ``yokai_batch.launcher.routing``, it will replace your configured default from autowiring perspective.

.. seealso::
   | :doc:`What is a job launcher? </core-concepts/job-launcher>`


Configure the JobExecution storage
------------------------------------------------------------

You can have only one storage for your ``JobExecution``, and you have several options:

* ``filesystem`` will create a file for each ``JobExecution`` in
  ``%kernel.project_dir%/var/batch/{execution.jobName}/{execution.id}.json``
* ``dbal`` will create a row in a table for each ``JobExecution``
* ``service`` will use a service you have defined in your application

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      storage:
        filesystem: ~
        # Or with yokai/batch-doctrine-dbal (& doctrine/dbal)
        # dbal: ~
        # Or with a service of yours
        # service: App\Batch\MyCustomStorage # the id of your storage service

.. note::
   The default storage is ``filesystem``, because it only requires a writeable filesystem.
   But if you already have ``doctrine/dbal`` in your project, it is highly recommended to use it instead.
   Because querying ``JobExecution`` in a filesystem might be slow, especially if you are planning to add UIs on top.

You can also configure the storage using a DSN string, which is especially useful
to switch storage per environment via an environment variable:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      storage: '%env(BATCH_STORAGE_DSN)%'

All storage DSN use the ``scheme://...?options`` format. Every scheme has its own associated factory:

* ``filesystem://{dir}``: a `FilesystemJobExecutionStorage <https://github.com/yokai-php/batch/blob/1.x/src/Storage/FilesystemJobExecutionStorage.php>`__, configurable options:

  * ``serializer``: the service id of the serializer to use (defaults to ``JsonJobExecutionSerializer``)
  * Example: ``filesystem://%kernel.project_dir%/var/batch``
  * Example with options: ``filesystem://%kernel.project_dir%/var/batch?serializer=Yokai\Batch\Serializer\JsonJobExecutionSerializer``

* ``dbal://{connection}``: a `DoctrineDBALJobExecutionStorage <https://github.com/yokai-php/batch-doctrine-dbal/blob/1.x/src/DoctrineDBALJobExecutionStorage.php>`__, configurable options:

  * ``table``: the table name to use (defaults to built-in default, use ``null`` to keep default)
  * Example: ``dbal://default``
  * Example with options: ``dbal://default?table=my_batch_table``

* ``service://service``: pointing to a service of your choice, configurable options:

  * ``id``: the id of the service to use (required, an exception will be thrown otherwise)
  * Example: ``service://service?id=App\Batch\MyCustomStorage``

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
   | :doc:`What is a job execution storage? </core-concepts/job-execution-storage>`

Configure the JobExecution id generator
------------------------------------------------------------

When it is created, every ``JobExecution`` is assigned with a unique identifier.
You can configure what your id will be like:

* ``uniqid``: a `UniqidJobExecutionIdGenerator <https://github.com/yokai-php/batch/blob/1.x/src/Factory/UniqidJobExecutionIdGenerator.php>`__
* ``symfony.uuid.random``: a `RandomBasedUuidJobExecutionIdGenerator <https://github.com/yokai-php/batch-symfony-uid/blob/1.x/src/Factory/RandomBasedUuidJobExecutionIdGenerator.php>`__
* ``symfony.uuid.time``: a `TimeBasedUuidJobExecutionIdGenerator <https://github.com/yokai-php/batch-symfony-uid/blob/1.x/src/Factory/TimeBasedUuidJobExecutionIdGenerator.php>`__
* ``symfony.ulid``: a `UlidJobExecutionIdGenerator <https://github.com/yokai-php/batch-symfony-uid/blob/1.x/src/Factory/UlidJobExecutionIdGenerator.php>`__

.. note::
   The default id generator is ``uniqid``, because it only requires the function with the same name that is a PHP standard.

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      id: uniqid
      # Or with yokai/batch-symfony-uid (& symfony/uid)
      # id: symfony.uuid.random
      # id: symfony.uuid.time
      # id: symfony.ulid

Clock of the job executions
------------------------------------------------------------

The dates of the job executions come from a :doc:`clock </core-concepts/clock>`.
The bundle uses the clock of your application when there is one
(the ``clock`` service, or else the ``Psr\Clock\ClockInterface`` service),
and the ``SystemClock`` of the library otherwise.
There is nothing to configure.
The clock used by the bundle is the ``yokai_batch.clock`` service:
define a service, or an alias, with this id to give the bundle a clock of its own.

Configure job execution log storage
------------------------------------------------------------

By default, job execution logs are kept in memory during the execution,
and stored with the job execution by the job execution storage.
You can configure a different strategy using the ``logging`` key:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      logging:
        type: memory  # memory (default) | null | stream | service

* ``memory``: keeps logs in memory, then stores them with the job execution (default) — suitable when you have few logs per job
* ``null``: discards all logs
* ``stream``: writes one log file per job execution via Monolog (requires ``yokai/batch-monolog``)
* ``service``: delegates to a custom service implementing ``JobExecutionLoggerFactoryInterface``

Stream logging (file-based)
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The ``stream`` type writes one log file per job execution via Monolog's ``StreamHandler``.
It requires the ``yokai/batch-monolog`` package:

.. code-block:: shell

    composer require yokai/batch-monolog

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      logging:
        type: stream
        stream:
          directory: '%kernel.logs_dir%/batch'  # where log files are stored
          sub_directories: 0                     # number of subdirectory levels (0 = flat)
          chars_per_directory: 2                 # characters in each subdirectory name
          processors: []                         # list of Monolog processor service ids
          formatter: ~                           # Monolog formatter service id (optional)

.. note::
   Subdirectory names are taken from a hash of the job execution id, so files are spread evenly
   whatever the id generator.
   With ``sub_directories: 2`` and ``chars_per_directory: 2``, a job execution with id
   ``60996f72`` would be stored at ``{directory}/38/06/60996f72.log``.
   This is useful when a large number of job executions are expected.

.. warning::
   The directory must be shared by every process that launches, executes or displays job executions
   (web server, Messenger workers, etc.).
   Otherwise, the user interface shows empty logs for executions which ran elsewhere.

.. note::
   Job executions stored before switching to ``stream`` keep the logs they were stored with:
   their logs are still displayed, and logs written to them afterwards are stored with the job execution.

.. seealso::
   | :doc:`Bridge with Monolog </bridges/monolog>`

Custom logger factory service
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

If none of the built-in types fit your needs, you can point to your own service:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      logging:
        type: service
        service: App\Batch\MyJobExecutionLoggerFactory

.. _symfony-warnings:

Configure the warnings kept
------------------------------------------------------------

A job execution counts every warning, but only keeps some of them,
as its :doc:`warning policy </core-concepts/warning-policy>` decides.
Configure the thresholds of this policy with the ``warnings`` key, for all jobs, and for some jobs:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      warnings:
        # rank of the last warning kept with each detail (full, reduced, none), defaults to { 1000: reduced }
        thresholds: { 100: full, 1000: reduced }
        # the same for the traces of the exceptions, defaults to { 10: full, 1000: reduced }
        traces: { 10: full, 1000: reduced }
        jobs:
          import_products:
            # traces come from the global configuration above
            thresholds: { 10000: reduced }
          export_orders:
            service: App\Batch\ExportWarningPolicy

Beyond the last threshold, warnings are only counted, and traces are not kept: ``thresholds: {}`` keeps no warning.
A job that is not listed under ``jobs``, or listed without any key, uses the global configuration.
A job that configures only ``thresholds`` (or only ``traces``) takes the other one from the global configuration;
when the global configuration is a ``service``, such a job must configure both, or a ``service`` of its own.

Instead of thresholds, ``service`` points to a service of yours, implementing ``WarningPolicyInterface``.
For instance, to keep every warning in full (objects of the context are still replaced by their representation):

.. code-block:: yaml

    # config/services.yaml
    services:
      app.unbounded_warning_policy:
        class: Yokai\Batch\Reporting\TieredWarningPolicy
        factory: ['Yokai\Batch\Reporting\TieredWarningPolicy', 'unbounded']

    # config/packages/yokai_batch.yaml
    yokai_batch:
      warnings:
        service: app.unbounded_warning_policy

The user interface shows the number of warnings of a job execution,
and below the warnings that were kept, how many were only counted.

.. _symfony-progress:

Configure how often the progress is stored
------------------------------------------------------------

A running job stores its progress at most once per interval of time,
see :ref:`how often an item job stores its progress <item-job-progress>`.
Configure this interval with the ``progress`` key, in seconds, for all jobs, and for some jobs:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      progress:
        # defaults to 5, 0 stores the progress after each batch
        interval: 10
        jobs:
          import_products: 60
          export_orders: 0

A job that is not listed under ``jobs`` uses ``interval``.
A child job that is not listed uses the interval of its closest parent that is.
Unlike ``warnings.jobs``, where only the name of the job launched counts, a child job can have an interval of its own.
The interval is a matter of performance: storing a job execution costs more as it grows,
and a short interval makes a long job slower.

The interval applies to the jobs built with the ``Yokai\Batch\Job\JobExecutionTicker`` service:
inject it to build an ``ItemJob`` or a ``JobWithChildJobs``, and in a job of yours that stores its progress.


.. _symfony-stale-executions:

Configure when a job execution is considered dead
------------------------------------------------------------

The ``FailStaleJobExecutionsJob`` marks as failed the job executions that are still running,
and silent for longer than the threshold of their job, see :doc:`/core-concepts/dead-process`.
Configure the thresholds with the ``stale_executions`` key, as relative durations, for all jobs, and for some jobs:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      stale_executions:
        # defaults to "1 hour"
        default_threshold: 30 minutes
        jobs:
          import_products: 3 hours
          send_newsletters: 10 minutes

A job that is not listed under ``jobs`` uses ``default_threshold``.
As for ``progress.jobs``, a job execution that runs a child job uses the threshold of this child, if it is listed,
or of its closest parent that is.
A threshold must be longer than the longest silence of the job: its progress interval plus the time of one batch,
for an ``ItemJob``, and its whole duration for a job that never calls the ``JobExecutionTicker``.

The job is registered under the ``yokai_batch.fail_stale_job_executions`` name: run it periodically,
with the ``yokai:batch:fail-stale`` command, or with a scheduler.
The job and the command are not registered when the storage cannot be queried.


User interface to visualize ``JobExecution``
------------------------------------------------------------

The package is shipped with a few routes that will allow you and your users, to watch for ``JobExecution``.

.. image:: /_static/images/symfony/ui/bootstrap5-list.png
.. image:: /_static/images/symfony/ui/bootstrap5-details.png
.. image:: /_static/images/symfony/ui/bootstrap5-children.png
.. image:: /_static/images/symfony/ui/bootstrap5-warnings.png

Installation
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

For the UI to be enabled, it is required that you install some dependencies:

.. code-block:: shell

    composer require symfony/translation symfony/twig-bundle

The UI is disabled by default, you must enable it explicitly:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        enabled: true

You will also need to import bundle routes:

.. code-block:: yaml

    # config/routes/yokai_batch.yaml
    _yokai_batch:
      resource: "@YokaiBatchBundle/Resources/routing/ui.php"

Templating
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The templating service is used by the
`JobController <https://github.com/yokai-php/batch-symfony-framework/blob/1.x/src/UserInterface/Controller/JobController.php>`__
to render its templates.
It’s a wrapper around `Twig <https://twig.symfony.com/>`__, for you to control templates used,
and variables passed.

By default

* the templating will find templates like ``@YokaiBatch/bootstrap5/*.html.twig``
* the template base view will be ``base.html.twig``

The bundle ships no assets: the ``bootstrap5`` templates extend your base view,
which must load `Bootstrap <https://getbootstrap.com/>`__ 5.2 or later,
both its CSS and its ``bootstrap.bundle.js`` script (the job execution page uses its tabs).
The templates use no icon font: every button has a label.
The filter form is rendered with Symfony's ``bootstrap_5_layout.html.twig`` form theme,
whatever the ``twig.form_themes`` of your application.

The ``bootstrap5`` shortcut configures these defaults explicitly:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        templating: bootstrap5

You can configure a prefix for all templates:


.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        templating:
          prefix: 'batch/job/'

.. note::
   With this configuration, we will look for templates like ``batch/job/*.html.twig``.

You can also configure the name of the base template for the root views of that bundle:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        templating:
          prefix: '@YokaiBatch/bootstrap5'
          base_template: 'layout.html.twig'

.. note::
   With this configuration, the template base view will be ``layout.html.twig``.
   The ``prefix`` is required next to ``base_template``.

If these are not enough, or if you need to add more variables to context, you can configure a service:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        templating:
          service: 'App\Batch\AppTemplating'

And create the class that will cover the templating:

.. literalinclude:: symfony-framework/ui-templating-custom.php
   :language: php

.. note::
   You can also use the
   ``Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\ConfigurableTemplating``
   that will cover both prefix and static variables at construction.

Pagination
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The ``JobExecution`` list is paginated. You can configure the number of items per page and the size of
the page window around the current page:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        pagination:
          page_size: 20  # number of job executions per page (default: 20)
          page_range: 2  # number of pages shown on each side of the current page (default: 2)

Filtering
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The ``JobExecution`` list includes a filter form, but you will need another optional dependency:

.. code-block:: shell

    composer require symfony/form

Security
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

There is no access control over ``JobExecution`` by default, you will need another optional dependency:

.. code-block:: shell

    composer require symfony/security-bundle

Every security attribute the bundle is using is configurable:

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        security:
          attributes:
            list: ROLE_JOB_LIST # defaults to IS_AUTHENTICATED
            view: ROLE_JOB_VIEW # defaults to IS_AUTHENTICATED
            traces: ROLE_JOB_TRACES # defaults to IS_AUTHENTICATED
            logs: ROLE_JOB_LOGS # defaults to IS_AUTHENTICATED
            stop: ROLE_JOB_STOP # defaults to IS_AUTHENTICATED

Optionally, you can configure attributes of your own and register a voter for them.
This is especially useful if you need different access control rules per ``JobExecution``.

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        security:
          attributes:
            list: JOB_LIST
            view: JOB_VIEW
            traces: JOB_TRACES
            logs: JOB_LOGS
            stop: JOB_STOP

.. warning::
   Do not prefix these attributes with ``ROLE_``.
   Symfony's role voter also votes on such attributes, and with the default ``affirmative`` strategy,
   any user who has the role is granted access, whatever your voter decides.

The subject of the ``list`` attribute is ``null``.
The subject of the other attributes is a ``JobExecutionOverview``, in the list of executions as on the page of an execution:
it knows only the id, the job name, the status and the dates, and the same execution gets the same decision everywhere.

If your voter decides on something the overview does not know, like the parameters of the execution,
retrieve the complete execution from the storage in the voter, at the cost of one read per listed execution.

.. literalinclude:: symfony-framework/ui-voter.php
   :language: php

Stopping a job execution
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The page of a job execution that is pending or running has a "Stop" button,
for the users granted the ``stop`` attribute.
It posts to the ``yokai_batch.job_stop`` route, protected by a CSRF token,
then shows the page again: when the job runs, it shows when the stop was requested,
until the job stops at its next safe point.

The button needs CSRF protection, enabled with ``framework.csrf_protection``
(``composer require symfony/security-csrf``),
and a storage that supports stopping a job execution, see :doc:`/core-concepts/stopping-a-job`.
Without them, the page has no button.

Integration with SonataAdminBundle
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

If you are on a
`SonataAdmin <https://symfony.com/bundles/SonataAdminBundle/current/index.html>`__
project.
The bundle got you covered with dedicated templating services
and templates, for SonataAdminBundle 4.

.. image:: /_static/images/symfony/ui/sonata4-list.png
.. image:: /_static/images/symfony/ui/sonata4-details.png
.. image:: /_static/images/symfony/ui/sonata4-children.png
.. image:: /_static/images/symfony/ui/sonata4-warnings.png

.. code-block:: shell

    composer require sonata-project/admin-bundle

.. code-block:: yaml

    # config/packages/yokai_batch.yaml
    yokai_batch:
      ui:
        templating: sonata4

.. note::
   With this configuration, we will look for templates like ``@YokaiBatch/sonata4/*.html.twig``.

Customizing templates
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

You can override templates like
`described in Symfony’s documentation <https://symfony.com/doc/current/bundles/override.html>`__.
Examples:

* ``templates/bundles/YokaiBatchBundle/bootstrap5/list.html.twig``
* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/_parameters.html.twig``

.. note::
   The list template receives each execution as a ``JobExecutionOverview``:
   it knows only the id, the job name, the status and the dates.
   The page of an execution receives the complete ``JobExecution``.

But you can also register job name dedicated templates if you need some specific view for one of your jobs:

* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/{job name}/_children-executions.html.twig``
* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/{job name}/_failures.html.twig``
* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/{job name}/_general.html.twig``
* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/{job name}/_information.html.twig``
* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/{job name}/_parameters.html.twig``
* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/{job name}/_summary.html.twig``
* ``templates/bundles/YokaiBatchBundle/bootstrap5/show/{job name}/_warnings.html.twig``


Logger service that log in ``JobExecution``
------------------------------------------------------------

The batch logger will log inside the JobExecution.
In a Symfony project, you can use that with the symfony autowiring
by adding the ``#[Target('yokaiBatchLogger')]`` attribute to your argument
(relying on the argument name only is deprecated since Symfony 8.1).

.. literalinclude:: symfony-framework/logger-usage.php
   :language: php

.. seealso::
   | :doc:`What is a job execution? </core-concepts/job-execution>`
