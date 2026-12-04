# UI primitives review, batch two — November 26, 2026

Twenty-nine dialog/dropdown components and primitive exports were read completely; see the [hash-bound receipt](ui-primitives-batch2-2026-11-26-coverage.csv). Dialog focus-return and theme composable dependencies were also inspected without extending their existing review claims. Portal, prop/event and slot behavior delegate to Reka. No application persistence, provider calls or raw HTML insertion occurs in these files.

`DropdownMenuSubTrigger` declared and removed `inset` from forwarded props but omitted the `data-inset` attribute its padding selector required. Added the same conditional attribute used by the sibling item/label components. No application callers currently use this sub-trigger; this repairs its reusable contract. Scoped ESLint with `--no-ignore` passed (the ordinary invocation ignores generated-style UI wrappers). No mirror test was added for this reversible presentation correction. Main TypeScript/build validation is coordinated with the frontend agent.

Scroll-content pointer-outside behavior, focus containment/return, composed menus, accessible dialog names and actual keyboard/screen-reader interaction still require browser acceptance in application flows. This source review does not certify those flows or dependency provenance.
