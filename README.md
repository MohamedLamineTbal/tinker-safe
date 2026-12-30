# Tinker Safe

Tinker Safe is a Laravel package. It adds the command `php artisan tinker:safe`, which opens Tinker and undoes your
database changes when you exit.

Use it to try something on real data, such as deleting old records, without keeping the result.

## Install

You need PHP 8.3 or newer and Laravel 12 or 13.

```bash
composer require mohamedlaminetbal/tinker-safe
```

There is nothing to set up. Without `--dev`, it also works on your live site.

## Use

```bash
php artisan tinker:safe
```

This opens Laravel's own Tinker. Your changes look real until you exit, then they are undone:

```
INFO  Safe mode is on. Your database changes will be undone when you exit.

> User::query()->delete();
= 3

> User::count();
= 0

> exit

INFO  Safe mode is off. Your database changes were undone.
```

- It works with every database connection your app uses, and with `--execute`.
- Code that uses `DB::transaction()` works, and is undone too.
- `DB::commit()` is blocked, because it would save your changes for good.
- On MySQL and MariaDB, `truncate()` and table changes, such as adding a column, are blocked. These databases save them at
  once, so they could not be undone.
- `php artisan tinker` still works as before and saves your changes.

## What it cannot undo

Only database changes are undone. These are not:

- Sent emails, files and calls to other services.
- Queued jobs and cache, unless your app keeps them in the database.
- Changes saved by raw SQL that ends the transaction, such as `COMMIT`. On SQLite and PostgreSQL, the changes you make
  after it are saved too.

In the last case, you get an error on exit that says some changes may be saved for good.

## On a live site

Records you change stay locked until you exit, so other people's changes to them wait, and can fail. If your app searches
a table without an index, its changes to other records can wait too. On SQLite, nobody else can save anything until you
exit.

Change as little as possible and exit within seconds. For anything bigger, use a copy of your database.

## Known limits

- On PostgreSQL, a failed query blocks the queries after it. Run `DB::rollBack()` to continue. This undoes your changes
  so far, and safe mode stays on.
- On MySQL and MariaDB, all changes are refused with an error if the server's `binlog_format` is `STATEMENT`.
- Jobs, events and other code that wait for the transaction to be saved never run.
- A PHP fatal error or `dd()` closes Tinker. Your changes are still undone.
- If you press Ctrl+C while Tinker waits for you to type, your changes are undone but you don't get the message.
- It is tested with SQLite, MySQL 8.4, MariaDB 11.8, PostgreSQL 16 and SQL Server 2022. On Windows, it is only tested
  with SQLite. Ctrl+D does not close Tinker there, so type `exit`. It is not tested on a real live site yet.

## License

[MIT](LICENSE)
