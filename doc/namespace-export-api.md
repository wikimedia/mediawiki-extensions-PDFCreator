# Namespace export REST API

All routes require the `pdfcreator-export-namespaces` right, granted to `sysop`
by default. All authorized administrators can manage all exports, not just their
own. Existing PDFCreator routes remain unchanged.

## Implementation status

The API collects the namespace page list once, then queues one ProcessManager
process per namespace. Each process renders documents in chunks of ten, packages
its namespace into a private ZIP, and publishes that archive independently. The
export becomes terminal after every namespace process finishes. Actual parallel
rendering depends on the ProcessManager runner being configured with multiple
workers. One failed namespace does not prevent independent namespaces from
completing.

The initiating user's read permissions are checked during rendering. Revision
IDs are not pinned during collection. Without optional preparers, HTML providers
select the latest revision at render time.

Optional integrations can register ObjectFactory specifications in the
`PDFCreator.NamespaceExportPagePreparers` extension attribute. Each implements
`IPagePreparer` and prepares a page immediately before rendering, returning the
page specification and diagnostic log events. Preparers run in the worker, not
in the shared HTML provider.

ContentStabilization registers its own preparer when installed. It selects the
latest approved revision at this render-time preparation stage and supplies that
revision ID through the existing `rev-id`/`upToRevision` rendering path. Pages with
no approved revision become empty raw-content specifications and receive a
`no-approved-revision` log entry, regardless of the sysop's draft permissions.
Approved redirects become target-title notices, not destination content. There
is no ContentStabilization dependency or extension-specific branch in PDFCreator.

Extensions can add source wikis to the administration page through the
`PDFCreator.NamespaceExportSourceProviders` extension attribute. Each registered
ObjectFactory specification implements
`MediaWiki\Extension\PDFCreator\NamespaceExport\INamespaceExportSourceProvider`
and returns sources with `wikiId`, `label`, `url`, `restUrl`, and `apiUrl`. The
current wiki is included automatically. The browser uses each source's existing
namespace-export REST API, so the source wiki itself still checks its feature flag,
permission, CSRF token, and storage configuration. Source API and REST URLs must
be same-origin with the administration page.

Extensions can optionally register `PDFCreator.NamespaceExportStorageDirectoryResolvers`
to transform the configured storage path. Each ObjectFactory specification
implements `INamespaceExportStorageDirectoryResolver::resolveDirectory(?string): ?string`.
With no resolver registered, PDFCreator uses `PDFCreatorNamespaceExportDirectory`
unchanged.

Registered source providers may apply their own eligibility rules when offering
additional wikis, such as user access or a per-wiki opt-in. Each source wiki
must enable namespace exports and enforces its own permissions, configuration,
and storage. Rendering, export storage, and downloads remain on the source wiki.

Redirects are prepared as raw-content page specifications in the worker. Missing
page notices and document errors are also logged there. No namespace-specific
hooks or flags are needed in the shared page provider. Grouped rendering failures
identify the document and page list, not necessarily the failing constituent page.
Approval preparers log the approved revision IDs they select. Actual revision IDs
for ordinary latest-revision provider rendering are not currently captured.
No namespace-specific rendering hooks or render observer are used.

## Deployment

Configure a private absolute directory, outside the MediaWiki installation,
uploads and web document root. It must be accessible to both web and worker PHP:

```php
$wgPDFCreatorNamespaceExportDirectory = '/var/lib/mediawiki/pdf-exports';
$wgPDFCreatorNamespaceExportRetries = 0;
```

The directory stores small immutable plan metadata, per-namespace document
chunks, atomically updated status records, an append-only JSON-lines log, and
finalized archives. Render workers read only their current chunk. Older exports
with a monolithic plan are still supported and are chunked on their first worker
read. The directory must be persistent and shared across application/worker
hosts. No automatic expiry or quotas apply.
Missing storage configuration returns HTTP 503.

PHP's ZIP extension and the ProcessManager runner are required. Update Composer
dependencies using the deployment's normal workflow. ProcessManager is declared
in PDFCreator's Composer requirements; start its runner as described in that
component's README. Processes have no application-imposed timeout: the queue
stores `0`, which Symfony Process normalizes to a disabled timeout. SQL storage
requires a non-null timeout value. Multiple ProcessManager workers are needed to
render different namespaces concurrently.

`PDFCreatorNamespaceExportGrouper` is the name of an entry in the
`PDFCreator.NamespaceExportGrouper` registry. The default `single-page` entry
uses `SinglePageGrouper`, which creates one PDF per page, with
sanitized unprefixed page-title filenames such as `My_first_page.pdf` inside
`Dev_<Y-m-d_H-i-s>.zip`, not `Dev_My_first_page.pdf`. Spaces become
underscores and Unicode letters are preserved; unsafe characters become underscores, reserved device
names are prefixed, and long names are truncated safely. Case-insensitive naming
collisions receive a page-ID suffix (and a counter if necessary). Other groupers
can change document contents without changing the API. Logs map filenames to
page/document titles. Previously created exports retain their existing filenames.

ZIP filenames use the sanitized wiki site name, namespace name and export creation
timestamp in UTC, formatted as `Y-m-d_H-i-s`, for example
`Main_wiki_Dev_2026-10-22_14-30-59.zip` or
`Main_wiki_Main_2026-10-22_14-30-59.zip` for namespace 0.
Names and collision-safe ZIP filenames are saved in the immutable plan when the
export starts. Download file IDs remain stable, such as `namespace-1552`; they
are identifiers, not the visible filenames. Old queued plans without archive
names continue to use their original ID-based ZIP names.

## Routes

Paths are relative to `rest.php`.

| Method | Path | Success response |
| --- | --- | --- |
| GET | `/pdfcreator/export-sources` | 200, `{ "sources": [...] }` |
| POST | `/pdfcreator/exports` | 202, export metadata including `exportId` |
| GET | `/pdfcreator/exports` | 200, `{ "exports": [...] }` |
| GET | `/pdfcreator/exports/{exportId}` | 200, export metadata |
| GET | `/pdfcreator/exports/{exportId}/files/{fileId}` | 200, streamed ZIP attachment |
| GET | `/pdfcreator/exports/{exportId}/log` | 200, streamed UTF-8 text log |
| GET | `/pdfcreator/exports/{exportId}/namespaces/{namespaceId}/log` | 200, namespace-filtered log |
| POST | `/pdfcreator/exports/{exportId}/cancel` | 202, export metadata |
| DELETE | `/pdfcreator/exports/{exportId}` | 204, empty response |
| POST | `/pdfcreator/exports/{exportId}/namespaces/{namespaceId}/cancel` | 202, export metadata |
| DELETE | `/pdfcreator/exports/{exportId}/namespaces/{namespaceId}` | 204, empty response |

GET routes are read-only. Successful responses use `Cache-Control: private,
no-store`. Filesystem paths are never accepted as request parameters.

## Request bodies

Use `Content-Type: application/json`. Cookie-authenticated mutations require a
MediaWiki CSRF token in `token`; CSRF-safe authentication does not require it.
Tokens can be obtained through the action API (`meta=tokens&type=csrf`).

Start an export with one or more integer content namespace IDs:

```json
{ "namespaces": [0, 3000], "token": "<csrf-token>" }
```

Or select all currently configured content namespaces:

```json
{ "namespaces": "all", "token": "<csrf-token>" }
```

Empty selections, non-content namespaces, unknown namespaces, numeric strings,
and non-integer IDs are rejected with HTTP 400. Duplicates are removed and IDs
are sorted. Module, template, grouping, revision and storage options cannot be
supplied by callers.

Cancellation and deletion accept a JSON object containing `token`, or `{}` for
CSRF-safe authentication. The namespace-scoped cancellation route waits for an
active PDF backend call in that namespace, discards its result and staged output,
and allows other namespaces in the export to continue. The export-wide route
cancels every active namespace while retaining archives from namespaces that
already completed. Both leave the log and record. Namespace-scoped deletion is
allowed as soon as that namespace is completed, failed or cancelled, even while
sibling namespaces are still active. It removes only that namespace's ZIP and
metadata; deleting the last remaining namespace removes the export record and
log. The export-wide delete route continues to remove all namespaces, files and
logs. If a namespace worker terminates before finalization, a status request
reconciles that namespace's state, retains the record/log, and discards only its
private output.

## Results and errors

Export states are `queued`, `running`, `cancelling`, `cancelled`, `completed`,
`partially-completed` and `failed`. Namespace states additionally include `ready`
for privately staged archives, `cancelling` during namespace cancellation, and
`deleted` after namespace-scoped deletion. A completed namespace archive is
downloadable as soon as it is published, even while sibling namespaces are still
running. Finished namespaces can be deleted individually after the full export
finishes; the export-wide delete route removes the full export.

Namespace rendering failures include the document and constituent page titles,
the exact page where identifiable, an edit URL, and the error message. Missing
pages render the ordinary missing-page HTML and are logged, not failed. Redirects
render only a message naming the full target title and are logged separately.
Existing pages with empty content are not specially logged. Empty namespaces
produce an explanatory PDF and report `Completed: namespace contains no pages`.

Retries apply only to transient connection errors, HTTP 429 and HTTP 5xx backend
errors. The configured number counts additional attempts; the default performs
no retries. Page-content errors are not retried automatically.

Missing export/artifact IDs must produce HTTP 404; incompatible export states
produce HTTP 409. The HTTP
layer propagates `MediaWiki\Rest\HttpException` errors without converting failures
into success responses or exposing unexpected exception messages.