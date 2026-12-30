import { readFileSync } from "node:fs";
import { join } from "node:path";
import { expect, test } from "vitest";
import { Pointer, Registry, Validator, type JsonObject } from "../src/index.js";
import { DIRECTORY, problems } from "./fixtures.js";

// x-portable-bind: an annotation for hosts. The validator gives the same result without it and leaves the data alone;
// the pointer functions find what its sources hold (fixtures/bindings.json).

const read = (file: string): unknown => JSON.parse(readFileSync(join(DIRECTORY, file), "utf8"));

const strip = (key: string, value: unknown): unknown => (key === "x-portable-bind" ? undefined : value);

type BindingCase = { description: string; data: JsonObject; location: string; bindings: Record<string, string>; supplies: JsonObject };

const bindings = read("bindings.json") as BindingCase[];

test("the result is the same without the keyword", async () => {
  const base = "conformance/validation/keywords/bind";
  const json = JSON.stringify(read(`${base}.json`));
  const stripped = JSON.stringify(JSON.parse(json), strip);
  expect(stripped).not.toBe(json);
  const validator = (text: string): Promise<Validator> => {
    const { schema, registry } = JSON.parse(text) as { schema: JsonObject; registry: Record<string, JsonObject> };
    const reg = Registry.withTypes().add(schema, "test:bind");
    for (const [id, other] of Object.entries(registry)) reg.add(other, id);
    return Validator.create(reg);
  };
  const [withBind, without] = [await validator(json), await validator(stripped)];
  for (const { description, data } of read(`${base}.test.json`) as { description: string; data: unknown }[]) {
    const before = JSON.stringify(data);
    expect(withBind.validate(data, "test:bind").errors, description).toEqual(without.validate(data, "test:bind").errors);
    expect(JSON.stringify(data)).toBe(before);
  }
});

test.each(bindings.map((c) => [c.description, c] as const))("what the sources hold: %s", (_description, c) => {
  const supplies: JsonObject = {};
  for (const [name, pointer] of Object.entries(c.bindings)) {
    const [found, value] = Pointer.resolveRelative(pointer, c.location, c.data);
    if (found) supplies[name] = value as JsonObject;
  }
  expect(supplies).toStrictEqual(c.supplies);
});

test("bindings.json is valid", async () => {
  expect(await problems(bindings, "bindings.schema.json")).toEqual([]);
});
