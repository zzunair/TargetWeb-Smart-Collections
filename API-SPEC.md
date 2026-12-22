# TW Smart Collections: TWeb Sync Spec

**Status:** Built and tested on the plugin (not yet released). Section 5 and the product fields in section 6 use standard WooCommerce and already work today.
**Audience:** TargetWeb (TWeb) team
**Purpose:** Let TWeb create and manage "model" collections in WordPress, and put products into them with a tag, the same way it works in Shopify.

---

## 1. How it works in one minute

```
TWeb                                         WordPress
----                                         ---------
1. Create collection  ───────────────────►  Category "ST500" with rule:
   (rule: tag = model:ST500, is_model=true)    Tag equals "model:ST500"

2. Sync parent products with tag   ──────►   Product is saved
   "model:ST500"                              ► plugin checks the rules
                                              ► product is added to category "ST500"

3. Link units to each parent       ──────►   Parent's child_product_ids is set
                                              ► units show in the parent's unit picker
```

Every model collection is a product category. The Models page lists every category that has `is_model = true`.

---

## 2. The three levels

| Level | What it is | How products get there |
|---|---|---|
| **1. Category (collection)** | A model, e.g. `ST500` | Created by TWeb (section 4). Has the rule `tag = model:ST500` and `is_model = true`. |
| **2. Parent products** | The products that sit in the collection. Several parents in one category are siblings. | TWeb adds the tag `model:ST500` to the product. WordPress files it into the category automatically. |
| **3. Units (child products)** | The sellable units of one parent | TWeb links them to the parent through the parent's `child_product_ids` field (section 6). **Units are not tagged.** |

Rules to remember:
- Only **parent** products get the model tag.
- Units must **not** get the model tag, so they never appear in the model category listing.
- Removing the tag from a parent removes it from the collection automatically.

---

## 3. Authentication and conventions

- **Base URL:** `https://{site}/wp-json/wc-tw-smart-collections/v1`
- **HTTPS only.**
- **Auth:** the same **WooCommerce REST API key** TWeb already uses for products (consumer key and secret, sent as HTTP Basic auth). The key needs **Read/Write** access and must belong to a user with the `manage_woocommerce` capability (an Administrator or Shop Manager). A WordPress Application Password for such a user also works. Read-only keys can only call the `GET` endpoints.
- **Format:** JSON, `Content-Type: application/json`.
- **Idempotent:** calling the same upsert twice gives the same result and creates no duplicates.
- **`external_id`:** TWeb's own stable ID for the collection. Letters, numbers and `_ . : -` only, up to 100 characters (e.g. the TWeb collection ID or the model code). The word `bulk` is reserved. WordPress stores it on the category and uses it to find the collection on later syncs. **Never reuse an `external_id` for a different collection.**
- **Errors:** standard WordPress REST format: `{"code": "...", "message": "...", "data": {"status": 400}}`.

---

## 4. Endpoints

### 4.1 Upsert a collection

`PUT /collections/{external_id}` (`PATCH` works the same way)

Creates the collection if the `external_id` is new, otherwise updates it. On an update, every field is optional and omitted fields are left unchanged.

**Body**

| Field | Type | Required | Notes |
|---|---|---|---|
| `title` | string | on create | Category name, e.g. `ST500` |
| `model_tag` | string | on create: one of `model_tag` / `conditions` | Shortcut. `"model:ST500"` creates the rule `tag equals model:ST500`. Do not send together with `conditions`. |
| `conditions` | array | on create: one of `model_tag` / `conditions` | Full rule form: `[{"attribute":"tag","operator":"eq","value":"model:ST500"}]`. Up to 20 conditions. Attributes: `category`, `vendor`, `tag`, `price`, `compare_at_price`, `inventory_stock`, `weight`, `title`, `variant_title`, `status`, `type`. Operators depend on the attribute (`eq`, `neq`, `gt`, `lt`, `contains`, `ncontains`, `starts_with`, `ends_with`). |
| `match` | `"all"` or `"any"` | no | Default `"all"`. |
| `is_model` | boolean | no | Default `false`. Set `true` for model collections so they appear on the Models page. |
| `slug` | string | no | Defaults to a slug from `title`. |
| `description` | string | no | Optional. Omit to leave unchanged. |
| `image_url` | string or null | no | Optional. WordPress downloads it and sets it as the category image. Omit = no change. `null` = remove the image. |
| `adopt_existing` | boolean | no | Default `false`. See below. |
| `apply` | `"async"` or `"sync"` | no | Default `"async"`. See below. |

**Existing category with the same name or slug.** If the `external_id` is new and a category with that slug already exists, the call returns `409 category_exists` unless `adopt_existing` is `true`. With `true`, WordPress attaches the `external_id` and the rule to the existing category.

**Applying the rule.** When the rule is new or changed, WordPress re-checks only the products it can affect (for example, products with that tag, plus products already in the category), not the whole catalog. `"async"` does this in the background and returns immediately. `"sync"` does it before responding, and is meant for small collections (up to 500 products; larger ones fall back to `"async"`). The response field `apply` tells you what happened: `"sync"` (done), `"async"` (queued) or `"none"` (the rule did not change, so nothing was re-checked).

**Warnings.** A problem with the optional image does not fail the call. The collection is saved and the response includes a `warnings` array (for example, an unreachable or non-image URL).

**Error codes**

| Status | `code` | When |
|---|---|---|
| 400 | `twsc_missing_title`, `twsc_missing_rule`, `twsc_invalid_rule`, `twsc_ambiguous_rule`, `twsc_invalid_external_id` | Invalid or missing fields |
| 401 / 403 | `twsc_forbidden` / WooCommerce auth error | Missing or insufficient credentials |
| 409 | `category_exists` | A category with that name or slug exists and `adopt_existing` is not `true` |
| 409 | `twsc_external_id_conflict` | The existing category already belongs to a different `external_id` |

**Request example**

```json
PUT /wp-json/wc-tw-smart-collections/v1/collections/tweb-model-st500
{
  "title": "ST500",
  "model_tag": "model:ST500",
  "is_model": true,
  "description": "ST500 series",
  "image_url": "https://cdn.example.com/models/st500.jpg"
}
```

**Response `200` (updated) or `201` (created)**

```json
{
  "external_id": "tweb-model-st500",
  "term_id": 87,
  "slug": "st500",
  "url": "https://site.com/product-category/st500/",
  "title": "ST500",
  "is_model": true,
  "match": "all",
  "conditions": [{"attribute":"tag","operator":"eq","value":"model:ST500"}],
  "tag": {"id": 41, "name": "model:ST500", "slug": "modelst500"},
  "product_count": 3,
  "created": true,
  "adopted": false,
  "apply": "async"
}
```

`image_url` in the response is the WordPress URL of the saved image (or `null`). `product_count` counts published products at the moment of the response, so it can still be rising while a background apply runs.

`tag` is the product tag that WordPress ensures exists for the rule (created if missing), so TWeb can use the returned `id` if it prefers IDs.

### 4.2 Bulk upsert

`POST /collections/bulk`

```json
{
  "collections": [
    {"external_id": "tweb-model-st500", "title": "ST500", "model_tag": "model:ST500", "is_model": true},
    {"external_id": "tweb-model-st520", "title": "ST520", "model_tag": "model:ST520", "is_model": true}
  ]
}
```

- Maximum **50** collections per call (more returns `400 twsc_bulk_too_large`).
- Each item takes the same fields as section 4.1, and must include `external_id`.
- Response: `{"results": [{"index": 0, "external_id": "...", "status": 201, "term_id": 87, "slug": "st500", "apply": "async"}, {"index": 1, "external_id": "...", "status": 409, "code": "category_exists", "message": "..."}]}`.
- One failing item does not stop the others. The HTTP status is `200` when every item succeeded and `207` when at least one failed, so always read the per-item `status`.

### 4.3 Read

- `GET /collections/{external_id}`: one collection (same shape as the upsert response). `404 twsc_not_found` if unknown.
- `GET /collections?page=1&per_page=50&is_model=true`: list, paginated (`per_page` up to 100). Headers `X-WP-Total` and `X-WP-TotalPages` are returned.

### 4.4 Delete

`DELETE /collections/{external_id}?delete_category=false`

- Removes the rule. Products the plugin placed in the category leave it at the next hourly check or the next time each product is saved. Products you assigned by hand stay.
- By default the category itself is **kept**. With `delete_category=true` the category is deleted too (products stay, they just lose the category).
- If you later `PUT` the same `external_id` again, the kept category is reused and the rule is recreated (send `model_tag` or `conditions` again).

### 4.5 Re-evaluate (support tool)

`POST /sync`: body `{"external_ids": ["tweb-model-st500"]}` re-checks the products for those collections in the background and returns `202` with `{"queued": [...], "not_found": [...]}`. An empty or missing body re-checks the whole catalog in the background (slow, use sparingly). Normally not needed, because products are checked whenever they are saved.

### 4.6 Link units to a parent (SKU based)

`child_product_ids` stores **WordPress product IDs**, which TWeb does not know until it has created the units. To avoid a lookup step, this endpoint accepts SKUs.

`POST /units/link`

```json
{
  "parent_sku": "ST500-A",
  "unit_skus": ["ST500-A-1", "ST500-A-2"],
  "mode": "replace"
}
```

| `mode` | Behaviour |
|---|---|
| `replace` (default) | The parent's unit list becomes exactly `unit_skus`. |
| `add` | Adds the SKUs to the existing list. |
| `remove` | Removes the SKUs from the list. |

Response: `{"parent_id": 15, "unit_ids": [35, 36], "missing_skus": []}`. Unknown SKUs (and a unit that is the parent itself) are returned in `missing_skus` and are not linked; the call returns `207` if some were missing. An unknown `parent_sku` returns `404 twsc_parent_not_found`. Parent and unit products must already exist in WordPress and be real products, not variations.

---

## 5. Tagging a parent product (works today, WooCommerce REST API)

Use the normal product endpoint. WooCommerce creates the tag if it does not exist.

```json
PUT /wp-json/wc/v3/products/15
{
  "tags": [ {"name": "model:ST500"} ]
}
```

Important:
- `tags` **replaces the whole tag list** on the product. Always send the product's full tag list, not just the model tag.
- The product is added to the category when it is saved. No other call is needed.
- To remove a parent from the collection, send the tag list without `model:ST500`.

**Tag matching rules**
- The rule matches the exact tag name `model:ST500`, case-insensitive. Use one consistent spelling (we suggest the model code in upper case).
- WordPress strips the colon from the slug, so the slug becomes `modelst500`. Matching works on the name, so this is harmless.

---

## 6. Product and category fields

All fields are plain WordPress meta. Product fields can be written through the WooCommerce REST API `meta_data` array.

### Parent / unit products

| Key | Type | Example | Used for |
|---|---|---|---|
| `child_product_ids` | array of integers (WP product IDs) | `[35, 36]` | The units of this parent. A non-empty list makes the product a parent. Prefer the SKU endpoint in 4.6. |
| `product_number` | string | `"ST500-A"` | Shown on the unit card. Falls back to the SKU. |
| `condition` | string | `"New"` or `"Used"` | Unit condition. Falls back to the product tag `New` or `Used`. |
| `category` | string | `"Chainsaws"` | Badge on the Models page card. Falls back to the model category name. |
| `siblings_products` | array of integers | `[18, 22]` | **Fallback only.** Not needed when parents are tagged into a model collection. |

Example (write the list directly, only if TWeb already has the WordPress IDs):

```json
PUT /wp-json/wc/v3/products/15
{
  "meta_data": [ {"key": "child_product_ids", "value": [35, 36]} ]
}
```

### Category

| Key | Type | Example | Used for |
|---|---|---|---|
| `is_model` | boolean | `true` | Shows the category on the Models page. Set through section 4.1. |
| image | attachment | n/a | Card image on the Models page. Set through `image_url` in section 4.1. |

---

## 7. Behaviour you can rely on

- A parent is placed in or removed from a collection every time its product is saved (including saves through the API), and again by an hourly background check.
- The plugin only removes categories it assigned itself. Categories set by hand are never removed.
- Deleting a collection rule does not delete products.
- The Models page shows one card per `is_model` category and links it to the first parent product in that category. Parents in the same category appear as siblings on the product page.
- Units that carry no model tag never enter the model category.

---

## 8. Test scenarios (acceptance)

1. **Create:** `PUT` a new collection with `model_tag: "model:ST500"` and `is_model: true`. Expect `201`, a category `ST500`, and a tag `model:ST500`.
2. **Repeat:** send the same `PUT` again. Expect `200`, no duplicate category.
3. **Add parent:** tag a parent product with `model:ST500`. Expect it in category `ST500`.
4. **Sibling:** tag a second parent with `model:ST500`. Expect two parents in the category, shown as siblings.
5. **Remove tag:** remove the tag from one parent. Expect it to leave the category.
6. **Units:** `POST /units/link` with two SKUs. Expect the parent page to show both units in the picker.
7. **Unit not tagged:** units do not appear in the category listing.
8. **Models page:** the collection appears on the Models page; setting `is_model` to `false` removes it.
9. **Conflict:** `PUT` a new `external_id` whose title matches an existing category. Expect `409`.
10. **Bulk:** `POST /collections/bulk` with 3 items, one invalid. Expect 2 succeed and 1 error.

---

## 9. Open items for TWeb to confirm

1. **`external_id` format:** which stable ID will TWeb use per collection?
2. **Images and descriptions:** will TWeb send them, or leave them empty? (Both are optional.)
3. **Units in the general shop and search:** should units be hidden there (WooCommerce catalog visibility `hidden`), or stay visible? This is separate from the model category listing.
4. **Collection deletes:** when a model is removed in TWeb, should the WordPress category be deleted or kept?
5. **Volume:** roughly how many model collections and parent products per site? This sets batch sizes.
