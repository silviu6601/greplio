# Geographic measurement specification (27 December 2026)

Supersedes the fixed 10×10 grid. Approved by the owner on 27 December 2026, together with Standard asynchronous execution.

## Extent and density are separate

- **Extent** is the radius: the distance from the business to each edge of a square. It follows the business category (`config/growth_geography.php`), is adjustable, and is never chosen to improve or worsen a result. Width is twice the radius; the corners are radius × 1.41 away.
- **Density** is the grid side: 3, 5, 7, 9, or a held 10. Spacing between neighbouring points is 2 × radius ÷ (side − 1). Odd sides include the exact centre.

## Free report

1. Every search is screened on 3×3.
2. A search is **mixed** when some but not all points are in the top three, or none is but the business is found. Mixed searches are expanded to 5×5, in order of demand, at most four per report.
3. The 3×3 points are exactly nine of the 25, so expansion buys 16.
4. A held finer grid is never replaced by a coarser one. A resume completes a grid at its own size.
5. A wider area for the three strongest searches is screened separately and never mixed into the main figures.

Larger grids (7×7, 9×9) use the same geometry (3 and 5 nest in 9) and are reserved for paying monitoring. They are configuration, not yet a customer feature.

## Execution

Report building queues searches (standard mode). Unfinished work is **pending**, never "not found": the report job returns to the queue and collects it by task identifier without paying again. A point the provider could not answer is "unavailable" and is excluded from totals; a grid with more than 5% unavailable is not used.

## Comparability

Compare only measurements with the same search, coordinates, zoom, depth, language and device. Reuse period for market measurements: 28 days; answers are purged within 30 days, cost records are kept.

## Wording

Reports say how many locations were checked, for example "We checked nine locations across your local area". Sampled locations are not customers, traffic or all of the area.

## Spending an approved run

A bulk run is one command with one name and one combined ceiling (`growth-report:close`). The emergency pause stays set; only that process lifts it, so ending the process restores it. The ceiling counts every purchase carrying the run's name, across days and reruns. A task the provider still reports unfinished after 60 minutes is abandoned: its cost stays recorded and it is not bought again in the reuse period.

## Which searches count

A search must belong to the business's trade: a pet clinic's service needs a word for animals, a garage's air conditioning search needs a word for vehicles, and a handyman's licensed trades wait for the owner to confirm them. Excluded measurements stay on record and are not reported.
