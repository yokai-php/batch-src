Upgrading
============================================================

Which guide do I follow?
------------------------------------------------------------

Each upgrade has its own guide, at the root of the repository:

* from 0.7 to 0.8: `UPGRADE-0.8.md <https://github.com/yokai-php/batch-src/blob/1.x/UPGRADE-0.8.md>`__
* from 0.8 to 1.0: `UPGRADE-1.0.md <https://github.com/yokai-php/batch-src/blob/1.x/UPGRADE-1.0.md>`__

If you start from an older version, follow the guides one after the other, in order.
For example, from 0.7 to 1.0, follow the 0.8 guide first, then the 1.0 guide.

Do I upgrade all packages together?
------------------------------------------------------------

Yes.
In 1.x, every bridge requires ``yokai/batch`` with ``^1.0.0``.
``yokai/batch-symfony-pack`` requires ``yokai/batch-symfony-console`` and ``yokai/batch-symfony-framework`` with ``^1.0.0`` too.
Upgrade all your ``yokai/batch*`` packages to the same version.

What changes from 0.8 to 1.0?
------------------------------------------------------------

The 1.0 guide covers these topics:

* requirements;
* new field: ``JobExecution::$launchedAt``;
* logger architecture refactoring (breaking);
* new bridge: ``yokai/batch-monolog``;
* Symfony bundle configuration: job execution log storage;
* Symfony bundle configuration: storage DSN;
* Symfony bundle configuration: UI pagination;
* Symfony bundle configuration: UI templates for Bootstrap 5 and SonataAdminBundle 4 (breaking);
* concrete classes are now ``final`` and/or ``readonly`` (breaking for subclasses);
* ``BatchStatus`` is now a backed enum (breaking);
* ``SortDirection`` is now a backed enum (breaking);
* new method ``QueryableJobExecutionStorageInterface::purge()`` (breaking for custom implementations);
* new method ``QueryableJobExecutionStorageInterface::overview()``, used by the list of the user interface
  (breaking for custom implementations, voters and overridden list templates);
* OpenSpout: ``HeaderStrategy`` and ``SheetFilter`` interface changes (breaking);
* stricter checks on invalid values (breaking for invalid usages);
* dates come from a PSR-20 clock (breaking);
* warnings no longer keep the item, and the memory they use is bounded (breaking);
* item jobs store their progress at most every 5 seconds (breaking).

Where is the 0.x documentation?
------------------------------------------------------------

It stays online at `yokai-batch.readthedocs.io/en/0.x <https://yokai-batch.readthedocs.io/en/0.x/>`__.
