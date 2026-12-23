# Benchmarks

These benchmarks measure how the library behaves on large volumes: the memory a job keeps, and the time it takes.
They are part of the monorepo only, and are not split into the packages.

They run with [PHPBench](https://phpbench.readthedocs.io/), each iteration in a separate PHP process.

## Run them

```bash
vendor/bin/phpbench run --report=memory
```

The Doctrine benchmarks need `pdo_sqlite`. The whole suite takes about two minutes.

Run a part of them with `--group` (`item-job`, `doctrine-dbal`, `doctrine-orm`), `--filter` (a subject name),
or by giving a file:

```bash
vendor/bin/phpbench run benchmarks/ItemJobBench.php --report=memory
```

## Prove that a change improves things

Measure the base branch, and store the results under a tag:

```bash
git switch 1.x
vendor/bin/phpbench run --tag=1.x --report=memory
```

Then measure the branch of the change, compared with that tag:

```bash
git switch my-change
vendor/bin/phpbench run --ref=1.x --report=memory
```

Each value is followed by its difference with the tag, for instance:

```text
| FilterUniqueProcessorBench | benchUniqueSkus | 500k | 3 | 43.959mb +0.00% | 1.960mb -95.43% | 0.29s -27.83% | ±1.54% |
```

Results are stored in `.phpbench/`, which git ignores.
Paste the table in the pull request.

## Read the results

| Column | Meaning |
|---|---|
| `mem_peak` | The highest memory used during the iteration. |
| `mem_final` | The memory still used once the job is over. Benchmarks keep their job, as a long-running process (a Messenger worker) keeps its services: what the components still reference shows here. |
| `mode` | The most frequent duration among the iterations. |
| `rstdev` | How much the durations vary between iterations. |

Memory is the same from one run to the next: a change of memory is a proof.
Durations depend on the machine and on what else runs on it: compare them on the same machine, and look at `rstdev`.

Benchmarks with two sizes tell how the cost grows: when doubling the items more than doubles the duration or the
memory, the cost is not linear.

## What they measure

| Benchmark | Scenario |
|---|---|
| `ItemJobBench` | An import job, one item in ten being skipped, run as the Symfony bundle runs it by default: logs in memory, warnings bounded by the default policy, job execution stored after each batch. Variants: items skipped without a warning, skipped on error, logs in files (`stream`), DBAL storage, every warning kept (`unbounded`). |
| `FilterUniqueProcessorBench` | Deduplicating items on a unique key, every key being different. |
| `DoctrineDBALBench` | Reading a table with an offset or with a cursor, inserting rows, listing stored job executions as the user interface does. |
| `DoctrineORMBench` | Reading every entity of a table, updating every entity found with the `ObjectRegistry`. |

## Write a benchmark

- Run jobs with `Support\Run::job()`: it executes the job as the launchers do, re-enables the garbage collector that
  PHPBench disables while measuring, and fails the benchmark if the job does not complete.
- Keep the job in a property of the benchmark, so that `mem_final` shows what its components keep.
- Prefer scenarios that challenge the library: many items, items skipped, large job executions.
- Give two sizes when the cost could grow faster than the number of items.
- Write files in `Support\Workspace`, a directory of the system temporary directory.
