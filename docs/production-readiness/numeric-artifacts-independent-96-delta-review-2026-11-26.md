# Independent numeric 96 delta review

Source-only follow-up to the 92 review. No project Python tests, models, constructors, training, providers or wheel installation were executed by this reviewer. Owner reports 96 passing Python controls; packaging-only direct SciPy pin/offline wheel verification is separate owner evidence.

Both prior residual findings are addressed in the current source: execution admission requires exactly zero anchor weight when disabled and never allows an over-cap weight; producer selection floors the existing tenth-step grid, so a maximum .66 admits at most .6 instead of rounding to .7. Existing objective, candidate grid and default .7 are retained. The new tests exercise tiny disabled weight rejection before native construction and the actual blend selector with .66, retaining a .6 positive.

Both producer package-version helpers now return executed source __version__, rather than potentially stale installed metadata. The new two-module test deliberately supplies stale distribution metadata. Tabular manifest now records package_version; period manifest already uses its helper. Source and project metadata both declare .3.0. No new issue established in this bounded delta.

Coverage CSV binds exact current hashes and distinguishes fully read small files from targeted larger inference/producer changes. Metadata-only SciPy dependency addition was read in pyproject; no broader dependency or wheel security certification. Earlier role, descriptor-byte/hash and manifest controls retain their prior scoped reviews; this report does not claim full generic inference/model acceptance, calibration, empirical validity or activation readiness.
