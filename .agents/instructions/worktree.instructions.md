---
applyTo: '**'
---
# Worktree mode guidance

These rules apply only when the task runs in a git worktree (worktree isolation mode).

- **Naming**: when starting a new task in worktree mode, first ask the user whether they want a custom worktree / branch name, then create it. If the user has no preference, name it automatically from the task.
- **Commit every change**: after completing each change, commit directly inside the worktree with a concise commit message that describes the changes; do not leave uncommitted work.
  - Do not push to the remote or update an existing PR immediately unless the user explicitly asks you to.
  - When a commit is made, report the commit result or SHA. If no commit was made, explain why to avoid making the user think no commit happened and repeat the instruction.
- **Merging**: when the user asks to merge the worktree into the current working branch, write the commit message yourself from the actual changes unless the user provides a preference or instructions.
- **Pushing**: after the user asks to push, push to the remote branch without waiting for remote CI to complete.
- **Continue working**: after a merge, if the user gives further instructions, keep working in the same worktree and commit each change. Merge it again only when the user requests it.
- **Database tests**: when a task requires database tests, first check whether the working branch environment already has a running database (local or Docker). If it does, use it directly and refer to [Database testing](../skills/test/references/database-testing.md).
  - When running tests in a worktree or when multiple sub-agents run tests concurrently, each agent must append a random suffix to its test database name to avoid conflicts. Do not use sequential numbers as suffixes. Drop the test database when testing is complete.
- **Vendor for tests**: a new worktree has no `vendor/`. After writing code, if tests need to run, first create a symbolic link to the main repository's `vendor` inside the worktree (`ln -s <main-repository>/vendor vendor`). If the link causes unresolved path issues or the main repository has no `vendor/`, remove the link and run `composer install` instead. Do not commit `vendor/`.
- **Keep the link until the end**: if the project's pre-commit hook depends on `vendor/bin/php-cs-fixer` (see [Code style](./cs.instructions.md)), the hook silently skips formatting when it is missing. Create the `vendor` link before the first commit (even if no tests are run) and keep it for the entire session. Remove it only after the entire task is complete, including every commit and merge. If the main repository's `vendor/bin/php-cs-fixer` does not exist, run `composer install` in the main repository first. Always use `git status` before committing to ensure `vendor/` is not staged.
- **Deleting**: if the user asks to delete a worktree, this usually means deleting the branch as well. First check whether there are uncommitted changes; if so, ask the user to decide how to proceed.
