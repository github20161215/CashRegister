import { writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';
import canonicalize from 'canonicalize';

const rfcSampleString =
  String.fromCharCode(0x20ac, 0x24, 0x0f, 0x0a) +
  "A'B" +
  String.fromCharCode(0x22, 0x5c, 0x5c, 0x22, 0x2f);
const rfcSampleInput = JSON.stringify({
  numbers: [333333333.33333329, 1E30, 4.50, 2e-3, 0.000000000000000000000000001],
  string: rfcSampleString,
  literals: [null, true, false],
});

const inputs = [
  ['key-order', '{"b":2,"a":1,"nested":{"z":true,"a":null}}'],
  ['numbers', '{"numbers":[333333333.33333329,1E30,4.50,2e-3,0.000000000000000000000000001]}'],
  ['unicode-escapes', '{"string":"€$\\u000F\\u000aA\'B\\"\\\\\\/","emoji":"😀"}'],
  ['utf16-key-order', '{"😀":1,"€":2,"ä":3,"a":4,"A":5}'],
  ['number-boundaries', '{"negzero":-0,"small":1e-7,"six":1e-6,"twenty":1e20,"twentyone":1e21}'],
  ['rfc8785-appendix-b-sample', rfcSampleInput],
];

const vectors = inputs.map(([name, input]) => ({
  name,
  input,
  expected: canonicalize(JSON.parse(input)),
}));

const output = resolve(fileURLToPath(new URL('../../testdata/jcs-vectors.json', import.meta.url)));
writeFileSync(output, JSON.stringify(vectors, null, 2) + '\n', 'utf8');
console.log(`WROTE ${output}`);
for (const vector of vectors) {
  console.log(`${vector.name}: ${vector.expected}`);
}
