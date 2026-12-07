# Bricks MCP Extensions guide

Bricks MCP Extensions adds abilities named `bricks-mcp/*` next to the Bricks abilities (`bricks/*`) on the same MCP server. It covers what Bricks does not: SEO, post status, featured image, editor mode, element moves, template resolution, global class categories, Unsplash, fonts and page diagnostics.

For layout, styling, dynamic data, query loops and components, read the Bricks guide first: `bricks/start-here`, then `bricks/get-builder-guide` with a topic. This guide (`bricks-mcp/get-guide`, resource `bricks-mcp://guide`) only covers the add-on and the gotchas that guide leaves out.

The guide resource and the prompts do not appear in `mcp-adapter-discover-abilities`. Clients that support MCP resources and prompts open `bricks-mcp://guide` and the prompts `bricks-mcp-audit-page`, `bricks-mcp-build-section` and `bricks-mcp-restyle-page` (the ability name with the slash turned into a hyphen). Any other client calls `mcp-adapter-get-ability-info` or `mcp-adapter-execute-ability` with the ability name, such as `bricks-mcp/get-guide` or `bricks-mcp/audit-page`.

## Which ability for which task

| Task | Use |
|---|---|
| Read or write page, post or element content | `bricks/get-page-elements`, `bricks/update-element`, `bricks/set-page-elements` |
| Lint a page before or after editing | `bricks-mcp/diagnose-page` |
| Run a pre-publish review | the `bricks-mcp/audit-page` prompt (`bricks-mcp-audit-page` on the MCP server) |
| Add a section with the site's classes and variables | the `bricks-mcp/build-section` prompt (`bricks-mcp-build-section`) |
| Restyle an existing page | the `bricks-mcp/restyle-page` prompt (`bricks-mcp-restyle-page`) |
| Meta title, description, Open Graph | `bricks-mcp/get-seo`, `bricks-mcp/update-seo` |
| Publish, schedule or unpublish | `bricks-mcp/set-post-status` |
| Featured image | `bricks-mcp/set-featured-image` |
| Make an existing post render with Bricks | `bricks-mcp/set-editor-mode` |
| Reorder or reparent an element | `bricks-mcp/move-element` |
| Which template renders a post | `bricks-mcp/resolve-templates` |
| Group global classes | `bricks-mcp/create-global-class-category`, `bricks-mcp/delete-global-class-category` |
| Stock photos | `bricks-mcp/search-unsplash`, `bricks-mcp/import-unsplash-photo` |
| Adobe Fonts and font loading | `bricks-mcp/list-adobe-fonts`, `bricks-mcp/update-font-settings` |

Every ability needs the same access as the Bricks builder: you can only touch posts you may edit and use the builder on. Site-wide settings, such as fonts, need an administrator. Administrators can switch single abilities off in the plugin settings.

## Page diagnostics

### bricks-mcp/diagnose-page

Read-only lint of one page, header or footer template. Input: `postId`, optional `area` (`content`, `header`, `footer`) as a guard; a mismatch returns an error.

Run it before editing an existing page and again after a large write. Each issue has `elementId` (null for page-level issues), `severity` (`error`, `warning` or `info`), `type`, `message` and `fix`. The fix names the Bricks ability that applies it. `status` is `clean`, `warnings` or `errors`.

Issue types:

- `root_placeholder`: `%root%` in `_cssCustom`. Bricks resolves it on writes, but data saved elsewhere may still hold it. Resend the CSS through `bricks/update-element`; do not write the selector by hand.
- `wrong_setting_key`: `_maxWidth` (use `_widthMax`), `_textAlign` (use `_typography["text-align"]`), `_animation*` (use `_interactions`, see `bricks/update-element-interactions`). These keys are silently ignored.
- `plain_string_color`: a color stored as `"#fff"` instead of `{"hex": "#fff"}` or `{"raw": "var(--name)"}`.
- `hardcoded_design_token`: a hex value that already exists as a palette color or global variable. Use the variable.
- `missing_global_class`: `_cssGlobalClasses` holds an id that no longer exists. When the global class list cannot be read completely, the check is skipped and an `info` issue (`class_check_skipped`) says so.
- `invalid_breakpoint`: a settings key such as `_padding:mobile` whose suffix is not a breakpoint on this site (`bricks/list-breakpoints`).
- `missing_mobile_padding`: a section, container, block or div has desktop `_padding` and no mobile override.
- `script_missing_tags`: `customScriptsHeader`, `customScriptsBodyHeader` or `customScriptsBodyFooter` holds JavaScript without `<script>` tags.
- `missing_wp_reset_postdata`: a code element runs `WP_Query` without `wp_reset_postdata()`.
- `invalid_query_shape` (`error`): a query loop without `query.objectType`, as loops saved before Bricks 2.5 are. Bricks rejects every write to the page with `invalid_query_shape` until it is set, even writes to other elements. Read the query with `bricks/get-page-elements` and send the complete query with `objectType` added through `bricks/update-element`; `"post"` keeps the output of a query saved without it.
- `orphaned_child`: an element lists a child that does not exist. `bricks/set-page-elements` replaces the whole page, so read the complete tree with `bricks/get-page-elements`, remove only the dangling id, and send the complete tree back with `expectedDocumentDigest` from that read.
- `link_without_accessible_name`: a linked `icon`, a linked `image` whose alt is empty (no `altText` and no alt on the attachment), or a linked `button` or `text-link` without text, and no `ariaLabel` or `title` on the element or its link and no `aria-label` or `title` in `_attributes`. An `aria-labelledby` in `_attributes` that points to an element on the page or in the active header or footer template that `bricks-mcp/resolve-templates` reports for it, or to an id in the HTML of a `text` setting, decides the name instead: the link is named only when that element has text, image alt (a `logo` prints its `logoText` as one of them), an `aria-label` or a `title`, itself or in a child that is not hidden (`aria-hidden="true"`, `hidden`, `display: none` or `visibility: hidden`, or a child element with `_display` `none` or `_visibility` `hidden`), and any other text, `ariaLabel` or alt does not help. Text HTML that cannot be parsed (no PHP DOM extension, or HTML that does not parse completely), an `image` whose only possible name is an alt from dynamic data, and a name that Bricks renders only when element conditions (`_conditions`) on that element, an ancestor or the naming child match, such as a heading shown only to logged-in visitors, are reported as unchecked instead of passing. When an active template cannot be read, matching ids in later page content or templates are unchecked because the unreadable template could contain the first match. Ids no element on the page or in those templates has are ignored. When an `aria-labelledby` decides the name, give that element text, or call `bricks/update-element` to remove the `aria-labelledby` entry from `_attributes` and set `link.ariaLabel` in the same call, sending the complete current `_attributes` and `link`; `link.ariaLabel` alone leaves the warning. Otherwise set `link.ariaLabel` with `bricks/update-element`, or alt text on the image.
- `placeholder_link`: a `button` or `text-link` whose external link URL is `#` or empty, and no click interaction handles it. Set the real destination with `bricks/update-element`.
- `dangling_fragment`: a linked `button`, `text-link`, `icon` or `image` whose external link URL is a same-page `#fragment` that no element on the page or in its active header or footer template renders as its id (`brxe-{elementId}`, the `_cssId` that replaces it, or an `id` in `_attributes`), and no click interaction handles it. `#top` is not reported. When the templates cannot be resolved or read, a target in the header or footer is not found, so ignore the warning then.
- `logo_text_mismatch` (`info`): a `logo` whose `logoText` is a domain other than the site's home URL. Bricks prints it as the logo alt text.
- `phantom_content`: a header or footer template also has content in the page content meta; Bricks ignores it.
- `invalid_page_template` (`error`): `_wp_page_template` is neither `default` nor a page template of the active theme, for example a file left from a previous theme. Other WordPress saves of the post then write their changes and fail with `invalid_page_template`, so a failed save has still changed the post. `bricks-mcp/set-post-status` resets it to `default` and reports `pageTemplateReset` only when the theme also lacks it for the new status; a template the theme offers for that status, such as one for published pages only, is kept (refused on a revision). Ask an administrator to set the meta to `default`.
- `legacy_fallback_shortcodes`: a page in Bricks mode whose `post_content` still holds shortcodes no plugin registers (for example `[vc_row]` or `[rev_slider]` left by a removed builder) and whose excerpt is empty. Bricks renders its own data, but search results, excerpts and the REST API show the fallback content with the raw shortcodes, which `strip_shortcodes()` cannot remove. An escaped `[[tag]]` is not reported. No ability here changes the excerpt or `post_content`: ask the user to set a manual excerpt (for example the meta description from `bricks-mcp/get-seo`) or to clear the fallback after a backup. Checked for pages, not header or footer templates.
- `multiple_seo_plugins`, `bricks_seo_output`, `bricks_opengraph_output`, `bricks_seo_stale_values`, `bricks_opengraph_stale_values`: stored settings indicate possible SEO or Open Graph output next to the active SEO plugin's own, as `bricks-mcp/get-seo` warns. Check the published page head before reporting a directive as live. The two `_stale_values` issues also carry the Bricks page settings in `staleValues`. Checked for pages, not header or footer templates.

Not checked, because Bricks rejects them on every write: unknown element types, invalid parent ids, duplicate ids, circular references and malformed image or link settings. Of the query shape, only a missing `query.objectType` is checked (`invalid_query_shape`).

Code elements: executing PHP is an administrator decision in the builder. Bricks abilities reject code-sensitive writes from agents, and `bricks/get-page-elements` redacts code the caller may not see. Report code problems to the user; do not try to enable code execution.

### bricks-mcp/audit-page (prompt)

Arguments: `postId`, optional `focus` (`all`, `seo`, `accessibility`, `performance`, `design`). Returns instructions that chain `bricks-mcp/diagnose-page`, `bricks/get-page-elements`, `bricks-mcp/get-seo` and `bricks/audit-design-system` into one report. It changes nothing.

## Content

### bricks-mcp/get-seo and bricks-mcp/update-seo

Read and write SEO fields through the active SEO plugin (Yoast SEO, Rank Math, SEOPress, Slim SEO), or through Bricks page settings when none is active. `get-seo` takes `postId` and returns `source`, `supportedFields`, the fields and an audit. `update-seo` takes `postId` and a `seo` object with only the fields to change (`title`, `description`, `noindex`, `nofollow`, `canonical`, `ogTitle`, `ogDescription`, `ogImage`, `twitterTitle`, `twitterDescription`, `twitterImage`, `focusKeyword`). An empty or whitespace-only string clears a text or URL field; on a supported URL field, a URL WordPress does not accept (such as a `data:` or `javascript:` URL) fails the request and changes nothing.

- Always call `get-seo` first. With an SEO plugin active, write SEO through `update-seo`, never through `bricks/set-page-settings`.
- With several SEO plugins active, the source is the first of Yoast SEO, Rank Math, SEOPress and Slim SEO. `audit.activeSeoPlugins` lists them all, and a `multiple_seo_plugins` warning says the others may print their own tags; confirm more than one set in the published page head before advising deactivation.
- A `rank_math_setup_unfinished` warning means Rank Math prints no head tags until its setup is completed or skipped: the meta is saved but not live. Report it to the site owner; never change Rank Math settings.
- Possible Bricks output next to an SEO plugin is its own title, description, robots and Open Graph tags from page settings, unless `disableSeo` and `disableOpenGraph` are on in Bricks > Settings > General. With an SEO plugin active, `audit.warnings` (and `warnings` in the `update-seo` result) has `bricks_seo_output` or `bricks_opengraph_output` for each output that is still on, and `bricks_seo_stale_values` or `bricks_opengraph_stale_values` with the Bricks page settings it may print in `staleValues`. The settings indicate possible output; the published page head decides what is live. A stale Bricks `noindex` or `nofollow` is an `error`: with `noindex` crawlers may drop the page, and with `nofollow` alone they may not follow its links, if that output is live. The check reads only the two settings: a `bricks/frontend/disable_seo` or `bricks/frontend/disable_opengraph` filter answers per page request, so confirm one in the published page head rather than dismissing the warning. Report the setting to the site owner; never change global Bricks settings. Stale values can be cleared with `bricks/set-page-settings` by sending each key as `null`; when `metaRobots` also holds directives that block nothing, such as `nosnippet`, send it with only those (the warning's `fix` names them) rather than `null`, so they are kept. When `metaRobots` holds only those directives, keep the stored setting, such as `nosnippet`. Suggest disabling Bricks SEO output only when another source already emits the directive; otherwise disabling it removes `nosnippet` from the page. A later audit names that fix and does not clear them.
- A `post_open_in_editor` warning in the `update-seo` result means the post's edit lock is active, which is held by whoever has it open in the editor, possibly the same user as the MCP request. The values are written, but saving that open editor tab without reloading it can overwrite them: Yoast SEO, for one, posts its hidden Open Graph fields empty and deletes the Open Graph title and description. Tell the user to reload the editor before saving, or to keep any unsaved edits elsewhere and close the tab without saving. The lock can miss a suspended tab that outlived it, and can outlast a recently closed tab whose lock was not released.
- Fields the source cannot store come back in `unsupported`. Slim SEO stores title, description, noindex, canonical, ogImage and twitterImage.
- Aim for titles of 30-60 characters, descriptions of 120-160, and an Open Graph image of 1200x630.

### bricks-mcp/set-post-status

Input: `postId`, `status` (`publish`, `draft`, `pending`, `private`, `future`), `date` for `future`. Bricks creates templates as drafts and has no ability to publish them. A template only applies on the site once it is published, so use this after `bricks/create-template` and `bricks/set-template-conditions`. Refused while another user is editing the post. A page template the active theme does not provide (such as `page-default.php` left by another builder) is reset to default, as the WordPress editor does, and the result names it in `pageTemplateReset`; tell the site owner. A template another request saves meanwhile is kept, and then no `pageTemplateReset` is reported. On a revision it is refused with `bricks_mcp_invalid_page_template` and nothing changes, since the reset would land on the parent. If WordPress fails after saving, the error's `postStatus` is the status now stored; when it saves the status but the template stays, the error is `bricks_mcp_page_template_reset_failed` with `postStatus` and `pageTemplate`, so ask an administrator to set the meta to `default`. If another request deletes the post permanently meanwhile, the error is `bricks_mcp_post_not_found`. If the post cannot be read back after the save, the error is `bricks_mcp_post_unreadable` and the stored status is unknown, so re-read the post before retrying. For a draft review of changes, use the Bricks draft abilities instead.

### bricks-mcp/set-featured-image

Input: `postId`, `attachmentId` (`0` removes it). The attachment must be an image already in the media library; upload with `bricks/upload-media` or import from Unsplash first. This does not place an image in the layout: edit the image element for that.

### bricks-mcp/set-editor-mode

Input: `postId`, `mode` (`bricks` or `wordpress`). Bricks renders a post only when it is in Bricks mode. Use `bricks` to enable Bricks on a post created without it before writing elements. Element data is kept when you switch to `wordpress`.

## Builder

### bricks-mcp/move-element

Input: `postId`, `elementId`, `parentId` (`0` for the root), optional zero-based `position` (omit to append). Moves an element with its whole subtree, which `bricks/update-element` cannot do. It goes through the Bricks save pipeline, so use `bricks/restore-revision` to undo. Get ids from `bricks/get-page-elements`. When `bricks-mcp/diagnose-page` is enabled, check the result with it.

### bricks-mcp/build-section (prompt)

Arguments: `page_id`, `description` (what the section should contain), optional `position` (an insertion hint such as "after the hero"; defaults to the end of the page). Returns instructions that start with `bricks/get-design-context`, find the insertion point with `bricks/get-page-elements`, and confirm that position can be honored before any element is created. It then builds a section, container and content elements with `bricks/add-element` using existing global classes and variables (no raw HTML). Breakpoint overrides from `bricks/list-breakpoints` and a check with `bricks-mcp/diagnose-page` are included only when that ability is available. A move with `bricks-mcp/move-element` is included only when that ability and `bricks/set-page-elements` are available. If `bricks/get-design-context`, `bricks/get-page-elements` or `bricks/add-element` is not available, the prompt names the missing prerequisite and says to write nothing. The prompt itself changes nothing.

### bricks-mcp/restyle-page (prompt)

Arguments: `page_id`, `style_changes` (the change in plain language). Returns instructions that read the page with `bricks/get-page-elements`, load `bricks/get-design-context` and use breakpoint data from that context when it is there, map the change onto existing classes, variables and Bricks settings, and apply it with `bricks/batch-update-elements` or `bricks/update-element`. A per-breakpoint edit calls `bricks/list-breakpoints` only when that ability is available; a desktop change still proceeds without it. A global-class edit with `bricks/update-global-class` is included only when that ability is available, and only for a site-wide change. `bricks-mcp/diagnose-page` is included only when that ability is available. The prompt then asks for a before/after summary per element. If a required ability is not available, the prompt names it and says to write nothing. The prompt itself changes nothing.

### bricks-mcp/resolve-templates

Input: `postId`. Returns which header, footer and content templates Bricks selects for that post and the competing matches. Use it when a template does not apply; use `bricks/list-templates` to browse the library. A template that is a draft never matches.

### bricks-mcp/create-global-class-category and bricks-mcp/delete-global-class-category

Create takes `name`; delete takes `categoryId` and moves its classes to Uncategorized, so it changes many classes at once. Assign a class to a category with `bricks/update-global-class`. List categories with `bricks/list-global-classes`.

## Media and fonts

### bricks-mcp/search-unsplash and bricks-mcp/import-unsplash-photo

`search-unsplash` takes `query` (plus `page`, `perPage`, `orientation`) and returns photo ids, sizes, preview URLs and photographer credits. It uses the Unsplash API key from Bricks settings and fails with a clear error when none is set. `import-unsplash-photo` takes a `photoId` from the search (optional `alt`, `title`, `postId`), downloads it into the media library with the credit as caption, and returns an `attachmentId`; importing the same photo twice returns the existing attachment (`duplicate: true`). Use the `attachmentId` with `bricks/update-element` (image elements), `bricks-mcp/set-featured-image` or a background. For other URLs or files use `bricks/upload-media`; to search the existing library use `bricks/find-media`.

### bricks-mcp/list-adobe-fonts and bricks-mcp/update-font-settings

`list-adobe-fonts` says whether an Adobe Fonts project is configured and lists its cached families with the `cssFamily` name to use in `_typography` (`{"font-family": "..."}`), plus the current font-loading settings. The project id is never returned and is set in Bricks settings. `update-font-settings` changes only `disableGoogleFonts`, `webfontLoading` (`""` for stylesheets or `webfontloader`), `customFontsPreload` and `googleFontsFilesystem`; Bricks does not let `bricks/set-global-settings` write these. Use `bricks/list-custom-fonts` and `bricks/update-custom-font` for uploaded fonts.

## Gotchas that Bricks' own guide does not cover

- Dynamic tags need context: `{post_title}` and similar render empty on static pages and only work in query loops and single templates.
- Text fields take a bare tag (`{post_title}`); image fields take `{"useDynamicData": "{featured_image}"}`; link fields take `{"type": "meta", "useDynamicData": "{post_url}"}`.
- Section, container, block and div take `_display` (`flex`, `inline-flex`, `grid`, `block`, `inline-block`, `inline`, `none`) with `_gridGap` for the gap (stored under that key for flex and grid alike), `_columnGap` and `_rowGap`, plus `_gridTemplateColumns`, `_gridTemplateRows` and the other grid keys when `_display` is `grid`. Other elements (heading, text, button, image) take `_display` without `grid` and `_gap` only for flex.
- `_cssCustom` rules target the persisted selector: `#brxe-{elementId}`, `#{_cssId}` when the element has a custom `_cssId`, `.brxe-{elementId}` inside component definitions and `.brxe-{cid}` on an instance. Writing `%root%` through `bricks/update-element` lets Bricks fill in the right one.
- A component instance's `name` and `cid` both equal the component id.
- Component properties without a `connections` map store values but apply nothing.
- Slot content lives in the page element array with `parent` set to the instance id, not in the component definition.
- Popup triggers are `_interactions` on elements; popup display settings are template settings. They are separate.
- The toggle-mode element does nothing unless dark mode colors are set in the Bricks color manager.
- Icon objects are `{"icon": "...", "library": "..."}`; the library is `fontawesomeSolid`, `fontawesomeRegular`, `fontawesomeBrands`, `ionicons` or `themify`.
- Gradients use `_gradient`, not `_background`: `{"_gradient": {"applyTo": "background", "gradientType": "linear", "angle": 135, "colors": [{"color": {"hex": "#667eea"}, "stop": "0"}, {"color": {"hex": "#764ba2"}, "stop": "100"}]}}`. For a variable or a full CSS gradient use `{"_gradient": {"applyTo": "background", "gradientType": "custom", "custom": "var(--hero-gradient)"}}`. Prefer variables for the colors.
- Breakpoint suffixes go on the setting key (`_padding:mobile_portrait`); read the real keys with `bricks/list-breakpoints` because sites can change them.
- Use `bricks/batch-update-elements` for many edits to one page instead of many single updates.
- Text settings accept HTML: `"text": "<strong>Bold</strong> and normal"`.
- A header or footer template keeps its elements in its own area, not in the page content. `bricks/get-page-elements` picks the right area from the template type, and `bricks-mcp/diagnose-page` reports content stored in the wrong place.
- Custom scripts (`customScriptsHeader`, `customScriptsBodyHeader`, `customScriptsBodyFooter`) need the `<script>` tags in the value and the `unfiltered_html` capability to write.
- Prefer native settings (`_padding`, `_typography`, `_background`) over `_cssCustom`; use global classes and theme styles for anything repeated across pages.
- Deprecated `_animation`, `_animationDuration` and `_animationDelay` keys must not be used; animations live in `_interactions`.
- After a structural change, when `bricks-mcp/diagnose-page` is enabled, run it, then read the page back with `bricks/get-page-elements` and `responseFormat: "summary"`.
