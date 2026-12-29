# 0009: Immutable properties as an annotation the host enforces

Status: proposed

## Context
Some properties are chosen when something is created and must not change afterwards: the type of a field decides which settings it has and how its values are stored. A schema could not say so. `readOnly` says something else, and a rule known only to one host's code is invisible to forms, API clients and agents that read the document.

Two systems already declare this:

- **Google [AIP-203](https://google.aip.dev/203)** defines the field behavior `IMMUTABLE` for a resource field that cannot change after creation. It combines with input or output, and with required or optional. In an update request, a service accepts the field when its value matches and answers with an error when the value would change. A field that is immutable only under some condition must not carry it.
- **Drupal core** has the validation constraint `ImmutableProperties` for config entities (`lib/Drupal/Core/Entity/Plugin/Validation/Constraint/ImmutablePropertiesConstraint.php`). Its validator skips a new entity. For an existing one it loads the stored entity and reports each listed property whose value differs. `FieldStorageConfig` (`modules/field/src/Entity/FieldStorageConfig.php`) lists `id`, `entity_type`, `field_name` and `type`.

## Decision
- **`x-portable-immutable: true` on the schema of a property** says that its presence and value are kept for the lifetime of the instance that contains it.
- **It belongs in Portable Schema** because it is a fact about the data, not about one host. Form generators, API clients and agents can read it before they send a change, and every host reads the same word.
- **It begins at creation.** The author of an instance has to be able to set the property once, and creation is the one moment every host has. Until then there is nothing to keep.
- **It is not `readOnly`.** `readOnly` says that the value is managed by the owner of the data, and that a client's attempt to change it is ignored or rejected. It makes no exception for creation. An immutable property is set by the client at creation. The builder does not write `readOnly`.
- **It is not write-once.** Write-once would keep the first value whenever it arrives. Here a property left out at creation is settled as absent and cannot be set later. Write-once is not part of this decision.
- **The host enforces it.** A validator sees one document. Only the host has the stored instance, knows which existing item a submitted one is, and knows who may see the value. A validator that asserted something would be guessing.
- **Absence and `null` are two states, and both are kept.** As in [`spec/normalization.md`](../../spec/normalization.md), a missing key is absent and a key with `null` is present. A property left out at creation stays absent, and a default added to the schema later does not fill it. A property created as `null` stays present and `null`. A host whose storage cannot tell the two apart cannot keep this promise in full.

## Consequences
- The verdict and the errors for a single document are the same with and without the keyword.
- Neither precedent settles absence: AIP-203 does not mention it for `IMMUTABLE`, and Drupal's `ConfigEntityBase::get()` returns `NULL` for a property that is not set. This rule is stricter than both.
- As in AIP-203, a property that is immutable only under some condition does not carry the keyword.
- **Compatibility:** a value that is not a boolean now makes the schema invalid. Before, the keyword was an unknown `x-` annotation and any value loaded.
- Exporters strip it with the other `x-portable-*` annotations, so a plain JSON Schema export no longer says that the property is immutable.
