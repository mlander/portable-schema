# 0010: Object bindings as an annotation the host resolves

Status: proposed

## Context
One object is used in several places, and some of its values are already known there: a field's storage needs the field's type, an invoice line needs the invoice's currency, a value of a map needs its own name. A schema could not say so. The author had to ask for the value twice, or a host had to know the connection from its own code, where forms, API clients and agents cannot see it.

`portable-typeBy` and `portable-refine` read other values too, but to choose or narrow a schema. They do not say that a property holds the value of another one.

## Decision
- **`x-portable-bind` on the receiving object** maps its direct property names to Relative JSON Pointers ([decision 0002](0002-relative-json-pointer.md)), counted from that object's location. It has the syntax of `source`.
- **It stands where the object is used,** not in the shared type: the type stays free of the parents it is used in.
- **Mappings are explicit.** Names are not matched on their own, and a name is one property, never a path.
- **It is an annotation.** A validator sees one document. Filling a value would change data, and comparing it would refuse requests a host is meant to complete.
- **The host resolves it:** permissions, conflicts, cycles and the validation of the completed object are its own.
- **A missing source supplies nothing,** and an explicit `null` is supplied as `null`, since absent and `null` are different ([`spec/normalization.md`](../../spec/normalization.md)).
- **A binding never creates an absent object or replaces a `null` one,** grants no permission and selects no operation.

## Consequences
- The verdict and the errors for a document are the same with and without the keyword.
- A request that leaves a bound property out can fail ordinary validation where the property is required. A host validates the completed object, or generates a schema for its callers.
- A name the object does not declare, or a pointer to nothing, is found by a host or a linter, not when the schema loads.
- A pointer that goes up ties the binding to the shape of the parent, which is why it is declared at the place of use.
- **Compatibility:** a malformed value now makes the schema invalid. Before, the keyword was an unknown `x-` annotation and any value loaded.
- Exporters strip it with the other `x-portable-*` annotations.
