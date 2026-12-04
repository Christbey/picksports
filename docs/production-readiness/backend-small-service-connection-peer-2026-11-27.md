# Backend small-service and connection peer — November 27, 2026

Twenty fresh small services received full source reads, selected by current reviewed-hash coverage rather than inventory-only rows. Nine additional files were independently read to peer the root small-service/AI cooldown review. Exact hashes, purpose and disposition are in the coverage CSV. This pass ran no PHP tests, model execution, providers, production queries or concurrent native server; the frozen full-suite checkpoint remains independent.

## AI cooldown peer

The current runtime and test hashes exactly match the owner's final receipt. Removing the expired reader's Cache::forget closes the demonstrated interleaving: a reader may see zero retry delay from an expired observation, but cannot delete a newer trip written after its read. The synthetic test checks preservation of that new value and a subsequent positive retry delay. Existing mocked narrative/quota controls remain present. No additional defect was established in this narrow change. The recorded three-test/fourteen-assertion acceptance belongs to the owner; this peer ran no tests.

The report correctly leaves concurrent writer/extension policy, cache TTL configuration and distributed fleet behavior uncertified. Weak-map injury preparation traverses loaded relations with cycle protection but may load player/scorer inputs, does not bound the complete graph and is not a current-state cache after model mutation. The readonly stored-object DTO does not itself prove storage identity. Capability and access declarations require their owning routes, entitlement and provider evidence; bypass ordering is not silently changed here.

## Named-connection source concerns awaiting actual evidence

CanonicalPredictionReadRepository::currentForEvent accepts a SportEvent but starts a static default CanonicalPrediction query. Caller search found a lifecycle test, not an active production controller call; this is a dormant helper ownership concern, not a demonstrated disclosure.

NflMatchupWorkloads accepts a collection of Game models but queries nfl_team_stats through the default DB facade. Its active matchup controller currently builds default-connection history, so alternate-target leakage is not inferred from source. CfbTeamEvidenceService likewise accepts a target Game and starts a static Game query; the guarded canonical builder already refuses mixed default-source ownership, while legacy/OFF semantics are distinct. These boundaries need exact colliding-ID and unchanged-default controls before any narrow repair. Mixed collections must be handled explicitly rather than choosing an arbitrary source.

A private four-control draft covers the repository and workload boundary with synthetic colliding IDs and default positives. It has not been copied into the checkout or run. The CFB and broader end-to-end persistence paths need separate justified tests and ownership coordination. No generic global connection rewiring is proposed.

## Other reviewed boundaries

Football metric input defaults are explicit source/model compatibility behavior, not proof of observed evidence. CFB quality replacement delegates to its independent-result evidence admission. Live score/rate outputs remain labeled provisional, and this source read does not validate or retune probabilities. NFL role selection distinguishes unknown starters from known relief and records exclusions. Workloads require a complete two-team row pair and nonnegative numeric fields before reporting snaps; source freshness/identity remains an owning caller concern.

The CFB pipeline stage has a finite cache lock but this review does not prove a long-running worker cannot outlive that lease or certify current owner fencing. Tuning-store read/modify/write does not establish concurrent update serialization. Neither was changed without actual defect evidence. Research eligibility, review classification ceilings, postseason cutoff selection, mapping pagination, travel/elevation provenance and source audit categories were read as declarations/algorithms; no provider facts, customer permission policy or numeric calibration acceptance is inferred.
