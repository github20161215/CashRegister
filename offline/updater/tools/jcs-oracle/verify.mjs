import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';
import canonicalize from 'canonicalize';

const file = resolve(process.argv[2] ?? fileURLToPath(new URL('../../testdata/jcs-vectors.json', import.meta.url)));
const vectors = JSON.parse(readFileSync(file, 'utf8'));
let failures = 0;
for (const vector of vectors) {
  const actual = canonicalize(JSON.parse(vector.input));
  if (actual !== vector.expected) {
    failures++;
    console.error(`FAIL ${vector.name}\nexpected=${vector.expected}\nactual=${actual}`);
  } else {
    console.log(`PASS ${vector.name}`);
  }
}
console.log(`VECTORS=${vectors.length} FAIL=${failures}`);
process.exit(failures === 0 ? 0 : 1);
