# Helsinki Linked Events Webhook

Exports events published in WordPress to the [Helsinki Linked Events API](https://api.hel.fi/linkedevents/v1/), so that they appear on [tapahtumat.hel.fi](https://tapahtumat.hel.fi/).

The integration is one way: nothing is read from the API into the site. It is the opposite direction to the [Helsinki Linked Events plugin](https://github.com/City-of-Helsinki/wordpress-helfi-linkedevents), whose structure this plugin is based on.

## Dependencies

### Required
- The theme's `event` and/or `exhibit` post types. The plugin creates no content types of its own.
- WP-Cron, or a real cron job calling `wp-cron.php`. The export never runs inside the save request.

### Recommended
- Polylang — without it only one language version of each event is exported.
- [Helsinki Museot TPR](https://github.com/City-of-Helsinki/wordpress-helfi-museot-tpr) — supplies the registry id used to resolve the event's venue. See *Venue* below.

## Configuration

A settings page "Linked Events settings" is created under the Settings menu.

| Setting | Meaning |
| --- | --- |
| API address | API root without a trailing slash, by default `https://api.hel.fi/linkedevents/v1`. Only https addresses under `hel.fi` or `hel.ninja` are accepted, since the key is sent there. |
| API key | Sent as the `apikey` header. Decides which organization the events are published as. |
| Publisher organization | Optional. Only needed when the key has rights to more than one organization. |
| Content types | Which of `event` and `exhibit` are exported. Nothing is exported until one is chosen. |
| Update to Linked Events | Whether the post-level checkbox of the same name is on by default (off unless set). Applies to every current and future post where an editor has not changed the checkbox. |
| Default keyword | Optional keyword id, such as `yso:p5121`, used when a post has no keyword of its own. See *Keywords*. |
| Photographer name or image source | Sent for an image whose attachment has no photographer. See *Images*. |
| Image alt text | Sent for an image whose attachment has no alt text. See *Images*. |
| Missing end time | End time sent for a post without an end date, such as a permanent exhibition: a year after the start (default) or a fixed time. Only the exported data gets it; the post is not changed. |

The API key can also be defined in `wp-config.php`, which keeps it out of a database that gets copied between environments. The constant wins, and the key can then not be edited on the settings page.

```php
define( 'HELSINKI_LINKED_EVENTS_WEBHOOK_API_KEY', '…' );
```

"Test connection" checks that the address answers and the key is accepted, but not that the key may publish as the chosen organization — that only comes out of the first real export.

### Keywords

Linked Events refuses to publish an event without keywords, and accepts only ids from its own vocabulary, such as `yso:p11185` — see [the keyword endpoint](https://api.hel.fi/linkedevents/v1/keyword/). Terms of the `event_type`, `event_keyword` and `event_audience` taxonomies therefore carry a "Linked Events keyword id" field for the matching id. A term without an id contributes no keyword. A post left with no keyword at all gets the default keyword, when one is set.

### Venue

Linked Events identifies Helsinki venues by service registry ids such as `tprek:20566`. The plugin reads the id from the `tpr_id` post meta — the value museot-tpr stores — of the `location` post the event points at through its `location_relationship` field. It never calls the service registry itself.

## How the export runs

1. A post of a selected type is published, or saved while published. It is queued when "Update to Linked Events" is on and the event has not ended, and taken off the queue otherwise. The checkbox follows the default on the settings page until an editor changes it, and applies to all language versions.
2. A single cron event is scheduled 30 seconds out, so that the editor does not wait for the API. Only one cron run exports at a time.
3. The cron run builds and checks the payload, registers the featured image, and sends the event.

Events are created with the id `{data source}:wp-{post id}`. When an earlier attempt already created the event — a timed-out request, or an id lost from the post — the API reports the id as taken and the event is updated instead of created twice. The data source comes from the API key and is learned from the first successful write, so the very first event gets its id from the API. **Test and production must use different API keys**, or the same post ids would update each other's events.

**Ended events are not exported.** Linked Events refuses to create or update an event whose end time — its own, or the one from the "Missing end time" setting — has passed. Such a post is not queued, and the metabox says why.

Only published posts are exported. **Unpublishing, trashing or deleting a post is not mirrored**: the event stays in Linked Events and has to be retired there by hand.

A whole Polylang translation group becomes one Linked Events event, with `name`, `description`, `short_description`, `info_url` and `provider` as language dictionaries. The other fields are read from the default language version, or from a published translation while that version is not published. The bookkeeping lives on the group's default language post. An export that would send exactly what was sent last time is skipped.

### Visibility

- The "Linked Events export" metabox on the post edit screen holds the "Update to Linked Events" checkbox and the "Maximum attendee capacity" field, both shared by all language versions, and shows the event id, when it was last exported, whether it is queued, why an ended event is not exported, and the last error.
- The "Export log" on the settings page keeps the last 100 export attempts, including the API's own validation messages.
- "Export all events" queues every published post of the selected types that has the checkbox on and has not ended — for the initial load, after changing the settings, or after the export has been broken.

## Field mapping

Defaults follow the Helmuseo theme's `event` and `exhibit` post types.

| Linked Events | Source |
| --- | --- |
| `name` | post title |
| `description` | `event_additional_le_description` / `exhibit_additional_le_description` when filled in, or else the post content; rendered and reduced to `p`, `br`, `strong`, `b`, `em`, `i`, `ul`, `ol`, `li`, `blockquote`, `abbr` and links, all of which Linked Events keeps. Any other tag is removed and its text kept. Headings become bold paragraphs, since Linked Events would show them as literal tags. |
| `short_description` | `hero_lead_text`, then the excerpt, then the start of the post content |
| `info_url` | permalink |
| `start_time` / `end_time` | `event_start_date` / `event_end_date`, read in the site's timezone; `exhibit_start_date` / `exhibit_end_date` as dates without a time. A missing end gets the "Missing end time" setting. |
| `location` | `location_relationship` → `location` post → `tpr_id` |
| `keywords` | `event_type` and `event_keyword` terms, or the default keyword |
| `audience` | `event_audience` terms |
| `in_language` | `event_language` terms |
| `provider` | `event_organizer` terms |
| `location_extra_info` | `exhibit_exceptional_opening_information`, exhibitions only. Shown on tapahtumat.hel.fi under "Location extra info", right after the description. |
| `offers` | `event_cost` and `event_cost_additional`, or their `exhibit_` equivalents. `event_additional_le_url` / `exhibit_additional_le_url` goes to `info_url`, which tapahtumat.hel.fi shows as the "Buy tickets" or "Enrol" button. An address without a scheme gets `https://`; one without a domain, such as the field's bare `https://` default, is left out. |
| `maximum_attendee_capacity` | "Maximum attendee capacity" in the metabox, a required whole number from zero up, 0 until set. Not shown on tapahtumat.hel.fi. |
| `images` | featured image, registered with the API's image endpoint once the other checks have passed |

Rules the API enforces:

- **Required fields.** An event missing any of `name`, `description`, `short_description`, `location`, `keywords`, `start_time` or `offers` is not sent, and the export log names the missing fields.
- **Price information is mandatory**, so an offer is always sent. An empty price means the venue's own admission applies, not that the event is free, so it is sent as `is_free: false`. A zero amount or a word for free admission is sent as `is_free: true`.
- **Length limits.** `short_description` is cut to 160 characters at a word boundary, `name` to 255, `location_extra_info` to 400 and `provider` to 512.
- **Languages have to agree.** A language that has a name must also have a description and short description, so a translation published without body text is dropped from the event rather than allowed to fail the whole export.
- **PUT behaves like PATCH**: fields a request does not mention are kept. The plugin therefore always sends the fields it manages, blank when empty — an empty string per language, `[]` for `audience`, `in_language` and `images`, `null` for `end_time` — so that a removed term or image disappears from tapahtumat.hel.fi. Required fields are the exception: they are left out when empty, so a mistake in WordPress cannot wipe a good value in the API.

### Languages

Finnish, Swedish and English are exported. Every multilingual field carries all three keys, blank for a language the event has no content in, so an emptied, unpublished or deleted translation is cleared in the API. Polylang slugs and WordPress locales are normalised, so `sv`, `sv_SE` and `sv-SE` all read as `sv`. A translation in any other language is not exported, and an `event_language` term is used only when its slug or name is one of the three.

### Images

Images are registered as `event_only`, which restricts their use to the event; the API's default `cc_by` would license museum photography onward. Linked Events fetches the file itself, so the media library has to be reachable from the internet. A failure is remembered for an hour rather than retried on every export.

The photographer is read from the attachment's `_photographer_text` (the Helmuseo theme's field), `_credit` or `photographer` meta, and the alt text from its alt text. When the attachment has none, the defaults from the settings are sent. An image is registered again when its file or any of these details change, since the registered image is not updated in place.

### Filters

Other post types and themes supply their own values through filters rather than by editing the plugin:

| Filter | Arguments |
| --- | --- |
| `helsinki_linked_events_webhook_payload` | `array $payload, WP_Post $canonical, WP_Post[] $group` |
| `helsinki_linked_events_webhook_place_id` | `string $place_id, WP_Post $post` |
| `helsinki_linked_events_webhook_keywords` | `string[] $keyword_ids, WP_Post $post` |
| `helsinki_linked_events_webhook_should_export` | `bool $should_export, WP_Post $canonical` |
| `helsinki_linked_events_webhook_keyword_taxonomies` | `string[] $taxonomies` — the taxonomies that show the keyword id field |
| `helsinki_linked_events_webhook_image_license` | `string $license, int $attachment_id` |

## Development

Point the API address at a test instance while developing, such as `https://linkedevents.api.test.hel.ninja/v1`, with its own API key.

## Collaboration
Raise [issues](https://github.com/City-of-Helsinki/wordpress-helfi-museot-linked-events/issues) for found bugs or development ideas. Feel free to send [pull requests](https://github.com/City-of-Helsinki/wordpress-helfi-museot-linked-events/pulls) for bugfixes and new or improved features.
