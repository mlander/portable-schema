# Vocabulary

This document covers `portable-check`, `x-portable-ui`, `x-portable-immutable` and `x-portable-bind`; the other keywords follow.

The syntax of every keyword is defined in [`v1/vocab.json`](v1/vocab.json). This document defines their semantics.

## `portable-check`

Named checks: validation logic that is implemented in code, not expressible with keywords. Examples: a value must be unique among stored data, or a reference must point to an existing entity.

```json
"title": {
  "$ref": "portable:label",
  "portable-check": { "drupal:UniqueField": {} }
},
"author": {
  "$ref": "portable:integer",
  "portable-check": { "drupal:ValidReference": {}, "drupal:ReferenceAccess": {} }
}
```

### Syntax

- **A map** from check names to their options.
- **Names are namespaced** by the integration that provides the check: `<namespace>:<name>`, e.g. `drupal:UniqueField`.
- **Options** are a JSON object, validated against the check's manifest.

### Evaluation

For each name, the validator asks for the check's result in this order:

1. **A local callback** registered for the name on the validator, if any. It overrides any provider.
2. **A provider** registered for the name.
3. **Otherwise** the check is reported in `unchecked` with reason `noProvider`.

Results:

- **Errors use the code `check.<name>`** (e.g. `check.drupal:UniqueField`), or sub-codes `check.<name>.<sub>` declared in the manifest.
- **An error may carry a rendered `message`.** Formatters use it instead of the catalog.
- **An error may carry a `location`**: a JSON Pointer relative to the location of the value the check was asked about. The error is reported at that location joined to the one it was asked about, e.g. `/deadline` + `/amount` = `/deadline/amount`. Without it, the error is reported where the check was asked. A `location` must name a value present in the instance. A `location` that is not a JSON Pointer, or names no value present in the instance (past the end of a list, a property the value does not hold), is a failed check: reported in `unchecked` with reason `error`, its errors dropped.
- **A check that could not run** is reported in `unchecked` with a reason (see [`errors.md`](errors.md)). It never counts as passed.

### Check manifests

Each check is described by a manifest, shipped by its integration, e.g. in a site schema dump:

```json
{
  "id": "drupal:UniqueField",
  "options": { "type": "object", "additionalProperties": false },
  "runs": "server",
  "messages": { "check.drupal:UniqueField": { "text": "{label} “{value}” is already taken." } }
}
```

| Key | Meaning |
|---|---|
| `id` | The namespaced name |
| `options` | A Portable Schema for the options. Linting checks schemas against it |
| `runs` | `server`: implemented only where the system's data lives. `both`: implemented in PHP and JS, and then covered by fixtures like keywords |
| `messages` | Source texts for the check's codes, in the [catalog format](../docs/decisions/0001-message-catalog-format.md) |

A local callback replaces a check's implementation, not its manifest: the name, options and codes stay the same.

## `x-portable-ui`

Hints for drawing a form from the schema: which widget to use, its options, and how keys are grouped and ordered. The validators attach no semantics to it, and `Exporter` strips it with the other `x-portable-*` annotations.

```json
{
  "type": "object",
  "properties": {
    "title": { "$ref": "portable:label", "x-portable-ui": { "weight": 0 } },
    "price": { "type": "number", "x-portable-ui": { "group": "pricing", "weight": 1 } },
    "currency": { "type": "string", "x-portable-ui": { "group": "pricing", "weight": 2 } }
  },
  "x-portable-ui": {
    "groups": {
      "pricing": { "label": "Pricing", "widget": "details", "options": { "open": false }, "weight": 10 }
    }
  }
}
```

### Syntax

An object. It is closed: a member not listed here makes the schema invalid.

| Member | Meaning |
|---|---|
| `widget` | The widget that draws the value, in the host's words, e.g. `time` |
| `options` | An object of options for that widget, e.g. a placeholder or help text |
| `fallback` | Widgets to try, in order, when the host does not have `widget` |
| `group` | The name of the group the key belongs to |
| `weight` | A number that orders the key among its siblings and groups; lower comes first |
| `groups` | A map from group name to a group, declared on the object schema whose `properties` name the groups |

A group is a closed object:

| Member | Meaning |
|---|---|
| `label` | Required. The group's label |
| `description` | Text shown with the group |
| `widget` | How the group is drawn, in the host's words, e.g. `fieldset` or `details` |
| `options` | An object of options for that widget, e.g. `{"open": false}` |
| `weight` | A number that orders the group among other groups and ungrouped keys |

### Placement

- **`x-portable-ui` is allowed on any schema.** The members a host reads depend on where it is: `widget`, `options`, `fallback`, `group` and `weight` on the schema of a key, `groups` on the object that holds the keys.
- **A group is declared once,** under `groups` on the object, and each key names it by `group`.
- **The dialect does not cross-check names.** A `group` that names no declared group, or a declared group that no key names, is not a validation error. The host decides how to draw such a key.

## `x-portable-immutable`

The property cannot change after the instance that contains it is created. Both its presence and its value are kept for that instance's lifetime. Example: the type of a field, which decides what its stored values look like.

```json
{
  "type": "object",
  "properties": {
    "field_type": {
      "type": "string",
      "title": "Field type",
      "description": "Determines which settings this field supports.",
      "minLength": 1,
      "x-portable-immutable": true
    },
    "label": { "$ref": "portable:label" }
  },
  "required": ["field_type"]
}
```

### Syntax

A boolean. `false` says the same as leaving the keyword out. Any other value makes the schema invalid; before this keyword was added, a schema with such a value loaded, as with any unknown `x-` annotation.

### Meaning

- **A value stays as it was created,** `false`, `0` and `""` included.
- **An optional property left out at creation stays absent.** It cannot be added later.
- **A property created as `null` stays present and `null`.**
- **The property can be set at creation,** where nothing else prevents it. The keyword does not imply `readOnly`.
- **It does not change what is valid.** Whether the property must be present is up to `required`, and whether it may be `null` is up to `type`.

### Instances and collections

- Immutability applies to the lifetime of the containing instance.
- Reordering an existing collection item preserves its immutable properties.
- A newly created item may establish its immutable properties.
- An immutable collection property preserves the collection as a whole, including membership and ordering.
- The host determines how to recognize existing and new instances.

A property of a list item. Each item keeps the `type` it was created with. Items can be added, removed and reordered:

```json
"components": {
  "type": "array",
  "items": {
    "type": "object",
    "properties": {
      "id": { "type": "string" },
      "type": { "type": "string", "x-portable-immutable": true },
      "label": { "type": "string" }
    },
    "required": ["id", "type"]
  }
}
```

Created as the first value, the list can become the second: `b` moved with its `type`, and `c` is new and sets its own. This host recognizes an item by its `id`.

```json
[
  { "id": "a", "type": "text", "label": "Summary" },
  { "id": "b", "type": "image" }
]
```

```json
[
  { "id": "b", "type": "image" },
  { "id": "a", "type": "text", "label": "Introduction" },
  { "id": "c", "type": "link" }
]
```

A list marked as a whole. Once created as `["de", "fr"]`, it cannot become `["fr", "de"]`, `["de"]` or `["de", "fr", "it"]`:

```json
"languages": {
  "type": "array",
  "items": { "type": "string" },
  "x-portable-immutable": true
}
```

### Evaluation

- **A validator asserts nothing.** It sees one document and has no earlier one to compare. The verdict and the errors are the same with and without the keyword.
- **The host enforces it across writes.** It compares a write with the stored instance and refuses a change.

For the schema above, both documents are valid. The second is refused by the host as an update of the first:

```json
{ "field_type": "text", "label": "Summary" }
```

```json
{ "field_type": "number", "label": "Summary" }
```

### Placement

**On the schema of the property,** for a list as a whole too: beside `items`, not inside it. With a nullable reference it stands beside `anyOf`, with the title and the other annotations:

```json
"owner": {
  "title": "Owner",
  "x-portable-immutable": true,
  "anyOf": [{ "$ref": "portable:email" }, { "type": "null" }]
}
```

`Exporter` strips it with the other `x-portable-*` annotations.

## `x-portable-bind`

Where a host obtains the values of an object's properties: from elsewhere in the same document. The object is described once and used in several places, and each place says what it supplies. Example: the storage of a field receives the type chosen for the field.

```json
{
  "type": "object",
  "properties": {
    "field_type": { "type": "string", "title": "Field type" },
    "storage": {
      "$ref": "example:field.storage",
      "title": "Field storage",
      "x-portable-bind": { "field_type": "1/field_type" }
    }
  },
  "required": ["field_type"]
}
```

### Syntax

A map with at least one entry, from a property name to a [Relative JSON Pointer](../docs/decisions/0002-relative-json-pointer.md).

- **The name is a direct property of the object that carries the keyword,** the receiving object. It is taken literally: `address.city` is one property with a dot in its name. To supply a property of a deeper object, put a binding on that object.
- **The pointer says where the value is.** It is counted from the receiving object's own location, not from the property's.
- **Anything else makes the schema invalid:** an empty map, a pointer that is not a string, a pointer in another form. Before this keyword was added, a schema with such a value loaded, as with any unknown `x-` annotation.
- **Only the syntax is checked.** A name the object does not declare, or a pointer to nothing, is not an error when the schema loads. A host or a linter can report it.

| Receiving object | Pointer | Reads |
|---|---|---|
| `/storage` | `1/field_type` | `/field_type` |
| `/lines/0` | `2/currency` | `/currency` |
| `/warehouses/london` | `0#` | The object's name in its map, `"london"` |

### Meaning

- **Where the source exists, the bound property holds the source's value,** whatever JSON value it is: `null`, `false`, `0` and `""` included.
- **A missing source supplies nothing.** The bound property is then neither created nor set to `null`. An explicit `null` at the source is a value and is supplied as `null`.
- **A binding alone never creates an absent object and never replaces a `null` object.** It applies where there is an object.
- **It grants no permission and selects no operation.**
- **It does not change what is valid.** Whether the property is required, and whether it or the object may be `null`, is said by the other keywords. It does not imply `readOnly` or `x-portable-immutable`.

### Evaluation

- **A validator asserts nothing and changes nothing.** It does not fill the property, compare it with the source or resolve the pointer. The verdict and the errors are the same with and without the keyword. A required property that is missing is an error although a binding could supply it, and a value that differs from the source's is valid.
- **The host resolves bindings,** checks permissions, handles conflicts and cycles, and validates the completed object. It may accept a request that leaves a bound property out although the complete object requires it.
- **How a host treats a request that sends the bound property itself is the host's matter.** For example, a host may accept an equal duplicate and refuse a conflicting one.

For the schema above, with `field_type` required in `example:field.storage`, a host can take the first document as a request and complete it to the second. Only the second is valid:

```json
{ "field_type": "text", "storage": { "cardinality": 1 } }
```

```json
{ "field_type": "text", "storage": { "cardinality": 1, "field_type": "text" } }
```

### Placement

**On the schema of the object, where the object is used:** beside the `$ref` or the object's own keywords. The referenced schema is not changed, so it can be used alone or with other bindings elsewhere. For the objects of a list it goes on `items`, for the values of a map on `additionalProperties`:

```json
{
  "type": "object",
  "properties": {
    "currency": { "type": "string" },
    "lines": {
      "type": "array",
      "items": {
        "type": "object",
        "properties": {
          "currency_code": { "type": "string" },
          "quantity": { "type": "integer", "minimum": 1 }
        },
        "required": ["currency_code"],
        "x-portable-bind": { "currency_code": "2/currency" }
      }
    },
    "warehouses": {
      "type": "object",
      "additionalProperties": {
        "type": "object",
        "properties": { "code": { "type": "string" } },
        "required": ["code"],
        "x-portable-bind": { "code": "0#" }
      }
    }
  },
  "required": ["currency"]
}
```

With a nullable object it stands beside `anyOf`, with the title and the other annotations.

`Exporter` strips it with the other `x-portable-*` annotations and keeps the constraints, so an exported schema can still require a bound property. The schema of what a caller sends is the host's to generate.
