# Changelog

## [3.1.1] - 2026-12-14

### Compatibility

- Added Laravel 13 support with PHP 8.3+ and Google2FA Laravel 3. Existing Laravel 11 and 12 projects retain their Composer constraints.
- Direct actions keep their per-action CSRF settings. Block forms and the admin login use framework protection.
- Explicit application routes, including Laravel's `/up` health check, take precedence over CMS pages.

### Added

- Schedule actions on managed queues. Workers pick up changes to active queues and their priorities between jobs.
- Duplicate nested fields, add template descriptions and choose block type icons.
- MCP tools for reading and uploading code files, validating action drafts, listing page types and reading individual global settings. Local file transfers require a compatible MCP proxy.

### Fixed

- Improved handling of nested settings, page attribute values, draft previews and large MCP results.

### Upgrade

Back up the database before upgrading. This release adds two migrations for template descriptions, block type icons and scheduled actions.

```sh
composer update templite/cms --with-all-dependencies --no-dev
php artisan cms:update
php artisan migrate:status
php artisan route:clear
php artisan queue:restart
```

For managed queues, run `php artisan queue:work --name=templite`. Existing workers with explicit queue names keep using those queues.

## [3.1.0] - 2026-11-09

### Added

- MCP tools `reorder_page_blocks` and `set_page_block_status`, plus positional insertion through `add_block_to_page(order)`.
- Complete point reads with `get_page_block` and `get_page_seo`.
- SEO, Open Graph and page image updates through MCP. Partial SEO updates preserve unspecified keys; `null` clears the object or image.
- Move-up and move-down buttons in the page editor, with keyboard focus and touch access.

### Fixed

- Storage actions can be loaded repeatedly even when comments contain class or namespace examples. Generated actions use the slug filename and implement CSRF protection.
- MCP action HTTP access is validated correctly and can be changed with `update_action`.
- Page assets and library links are rebuilt after adding, deleting, hiding or reordering blocks.
- Dragging an editor block no longer moves it twice. A failed reorder restores the previous list and order values.
- Oversized MCP results return valid JSON with an explicit error instead of a broken JSON fragment.
- Template guides provide the canonical asset wiring and block outlet; authoring guidance covers Blade, isolated SCSS and configurable CSP.
- The MCP access switch is available on the core settings screen after installation or upgrade.

### Changed

- `get_page` supports `with_data`, `with_blocks`, `offset`, `limit` and `page_block_id`. The default page size is 20 blocks; clients reading larger pages must follow `pagination.next_offset` or use a point-read tool.
- Live editor snapshots include current block statuses and unsaved SEO fields.

### Upgrade

```sh
composer update templite/cms --with-all-dependencies --no-dev
php artisan cms:update
php artisan migrate --force
```

The Docker image is a PHP runtime and installer. Existing installations update the CMS with the commands above; pulling a runtime image alone does not update an existing site's Composer dependencies.
