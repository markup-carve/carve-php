// Refreshes tests/fixtures/lint-cases.json from a carve-js checkout: the cases of
// lint/lint.test.mjs and lint/corpus-cases.json are added, and every case's findings
// are recomputed with that engine. Run with carve-js's own tsx:
//   <carve-js>/node_modules/.bin/tsx scripts/refresh-lint-cases.mts <carve-js> [--check]
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'

type Options = Record<string, unknown>
type Case = { trigger: string, near: string, options: Options, findings: unknown[][] }
type Source = { id: string, trigger: string, near: string, options?: Options }

const [jsDir, flag] = process.argv.slice(2)
if (jsDir === undefined) throw new Error('usage: refresh-lint-cases.mts <carve-js> [--check]')
const root = path.resolve(jsDir)
const target = path.join(import.meta.dirname, '../tests/fixtures/lint-cases.json')
const { lint } = await import(path.join(root, 'lint/lint.ts'))
const { CATALOG } = await import(path.join(root, 'lint/catalog.ts'))

const test = fs.readFileSync(path.join(root, 'lint/lint.test.mjs'), 'utf8')
const block = /^const CASES = (\[[\s\S]*?^\])$/m.exec(test)
if (block === null) throw new Error('no CASES block in lint/lint.test.mjs')
const sources: Source[] = [
  ...(new Function(`return ${block[1]}`)() as Source[]),
  ...(JSON.parse(fs.readFileSync(path.join(root, 'lint/corpus-cases.json'), 'utf8')) as Source[]),
]

const old = JSON.parse(fs.readFileSync(target, 'utf8')) as { cases: Record<string, Case> }
const cases: Record<string, Case> = {}
// A rule that is off by default is turned on in its case, as carve-js tests it.
const enabled = (id: string, options: Options): Options => {
  if (CATALOG[id]?.default !== 'off') return options
  const rules = (options.rules ?? {}) as Record<string, string>
  return { ...options, rules: { ...rules, [id]: rules[id] ?? 'on' } }
}
const same = (a: Case, b: Source) => a.trigger === b.trigger && a.near === b.near
  && JSON.stringify(enabled(b.id, a.options)) === JSON.stringify(enabled(b.id, b.options ?? {}))
for (const [name, entry] of Object.entries(old.cases)) cases[name] = { ...entry, options: Array.isArray(entry.options) ? {} : entry.options ?? {} }
for (const source of sources) {
  const taken = Object.entries(cases).filter(([name]) => name.split('#')[0] === source.id)
  if (taken.some(([, entry]) => same(entry, source))) continue
  let name = source.id
  for (let n = 2; name in cases; n++) name = `${source.id}#${n}`
  cases[name] = { trigger: source.trigger, near: source.near, options: source.options ?? {}, findings: [] }
}

const found = (source: string, options: Options, id: string) => lint(source, options)
  .filter((entry: { code: string }) => entry.code === id)
  .map((entry: { code: string, path: string, range?: { startOffset: number, endOffset: number }, message: string }) =>
    [entry.code, entry.path, entry.range?.startOffset ?? null, entry.range?.endOffset ?? null, entry.message])
const dropped: string[] = []
for (const [name, entry] of Object.entries(cases)) {
  const id = name.split('#')[0]
  if (CATALOG[id] === undefined) {
    dropped.push(`${name}: not in the catalog`)
    delete cases[name]
    continue
  }
  entry.options = enabled(id, entry.options)
  // Mirrors LintRulesTest: a migration notice is checked with `upgrade` on.
  const options = CATALOG[id].default === 'upgrade' ? { upgrade: true, ...entry.options } : entry.options
  entry.findings = found(entry.trigger, options, id)
  // A case with no finding stays: it checks that both engines report nothing.
  if (found(entry.near, options, id).length > 0) {
    dropped.push(`${name}: near miss reports`)
    delete cases[name]
  }
}

// A rule with no case of its own takes the clause cases carve-js tests it with.
const { HELD } = await import(path.join(root, 'scripts/corpus-held.ts'))
type Clause = { id: string, kind: string, input: string, options?: Options, files?: unknown,
  expected: { diagnostics?: { code: string, file?: string }[], notReported?: string[] } }
const clauses = (JSON.parse(fs.readFileSync(path.join(root, 'data/conformance/clause-cases.json'), 'utf8')).cases as Clause[])
  .filter((entry) => entry.kind === 'lint' && !HELD.has(entry.id) && entry.files === undefined
    && (entry.options?.extensions ?? entry.options?.includes) === undefined)
const covered = (id: string) => Object.entries(cases).some(([name, entry]) => name.split('#')[0] === id && entry.findings.length > 0)
for (const id of Object.keys(CATALOG)) {
  if (covered(id)) continue
  const positives = clauses.filter((entry) => entry.expected.diagnostics?.some((finding) => finding.code === id && finding.file === undefined)).reverse()
  const misses = clauses.filter((entry) => entry.expected.notReported?.includes(id))
  let pair: [Clause, Clause, unknown[][]] | null = null
  for (const positive of positives) {
    const findings = found(positive.input, positive.options ?? {}, id)
    const miss = findings.length === 0 ? undefined : misses.find((entry) => found(entry.input, positive.options ?? {}, id).length === 0)
    if (miss !== undefined) {
      pair = [positive, miss, findings]
      break
    }
  }
  if (pair === null) {
    if (positives.length > 0) dropped.push(`${id}: no clause pair holds under one option set`)
    continue
  }
  const [positive, miss, findings] = pair
  const options = positive.options ?? {}
  cases[`${id}#${positive.id}`] = { trigger: positive.input, near: miss.input, options, findings }
}

const head = execFileSync('git', ['-C', root, 'rev-parse', '--short=8', 'HEAD'], { encoding: 'utf8' }).trim()
const out = `${JSON.stringify({
  source: `carve-js ${head} lint/lint.test.mjs CASES and lint/corpus-cases.json; findings of that engine (scripts/refresh-lint-cases.mts)`,
  cases,
}, null, 1)}\n`
for (const line of dropped) console.error(line)
const missing = Object.keys(CATALOG).filter((id) => CATALOG[id].status !== 'void' && !covered(id))
console.error(`${Object.keys(cases).length} cases; catalog rules without a case: ${missing.length}`)
for (const id of missing.sort()) console.error(`  ${id}`)
if (flag === '--check') {
  const stale = JSON.parse(fs.readFileSync(target, 'utf8')).cases
  if (JSON.stringify(stale) !== JSON.stringify(cases)) {
    console.error('tests/fixtures/lint-cases.json is stale')
    process.exit(1)
  }
} else {
  fs.writeFileSync(target, out)
}
