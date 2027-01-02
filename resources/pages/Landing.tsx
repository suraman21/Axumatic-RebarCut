import { PlanPreview } from '../components/PlanPreview';
import { AppLink, SiteFooter, SiteHeader } from '../components/MarketingChrome';
import {
  IconAlert,
  IconArrow,
  IconBolt,
  IconChart,
  IconCheck,
  IconClock,
  IconCpu,
  IconDatabase,
  IconDoc,
  IconPlus,
  IconScissors,
  IconShield,
} from '../components/Icons';

/* Benchmarks quoted on this page, all from docs/benchmarks/*.json:
   - single-group-12-types XXXL: 9,998 pcs, 2,319 bars, 98.75% utilisation, 2.85 s
   - realistic-multigroup XXL:  4,996 pcs across groups, 0.78 s, 96.67%
   - validate.py: 616 randomised trials against an exact MIP, 0 disagreements */
const BENCH_ROWS = [
  { name: '9,998 pcs · 12 lengths · 1 group', time: '2.85 s', util: '98.75 %', bars: '2,319' },
  { name: '4,996 pcs · multi-group', time: '0.78 s', util: '96.67 %', bars: '1,426' },
  { name: '1,999 pcs · 12 lengths', time: '0.52 s', util: '98.68 %', bars: '481' },
  { name: '401 pcs · 6 m stock', time: '0.14 s', util: '95.78 %', bars: '158' },
];

const FEATURES = [
  {
    icon: IconChart,
    title: 'Pattern-based optimisation',
    body: 'Column generation with an exact knapsack price-out, an integer master and a repair pass — the structure that cutting-stock problems actually have, instead of a naive MIP that chokes at production sizes.',
  },
  {
    icon: IconScissors,
    title: 'Kerf, trim and offcut, to the millimetre',
    body: 'Every bar balances as pieces + kerf + trim + remainder = stock length. Offcuts above your reuse threshold are counted as reusable steel, not as waste.',
  },
  {
    icon: IconShield,
    title: 'Optimality you can defend',
    body: 'A plan is labelled PROVEN_OPTIMAL only when the bar count equals the computed lower bound. Otherwise it says BEST_FOUND or FEASIBLE — we never dress a heuristic up as an optimum.',
  },
  {
    icon: IconDoc,
    title: 'Plans that reproduce',
    body: 'Each run stores its parameters, patterns, bars and piece-to-row trace, so a plan printed for the shear line can be regenerated and audited months later.',
  },
  {
    icon: IconCpu,
    title: 'No queue, no worker',
    body: 'PHP calls a Python CLI on demand and validates the result JSON before it is stored, so the deployment target stays an ordinary shared-hosting account. Hosting compatibility itself is verified on the target server, not assumed.',
  },
  {
    icon: IconDatabase,
    title: 'Traceable to the BBS row',
    body: 'Every piece in a plan points back at the schedule row it came from, so a site query about one bar mark resolves to a stored record, not a screenshot.',
  },
];

const FAQ = [
  {
    q: 'How is this different from cutting rebar with a spreadsheet?',
    a: 'A spreadsheet sorts and sums. This solves the cutting-stock problem: it enumerates cutting patterns, prices them against the remaining demand, and searches for the smallest number of stock bars. On our reference instances that is the difference between what a first-fit heuristic leaves behind and the proven lower bound.',
  },
  {
    q: 'What does PROVEN_OPTIMAL actually mean?',
    a: 'That the number of bars in the plan equals a lower bound computed from the demand and the stock length — so no plan can use fewer bars. If the search cannot close the gap within the time budget, the plan is labelled BEST_FOUND with the gap shown, or FEASIBLE if it is only a valid plan. The label is a claim about evidence, not a slogan.',
  },
  {
    q: 'Does it handle our bar marks, grades and stock lengths?',
    a: 'Plans group demand by diameter and grade (for example Ø16 B500BWR) and take a stock length per group, so 6 m and 12 m stock, or CES 101 / Grade 60 schedules, are configuration rather than code changes.',
  },
  {
    q: 'Where does our data live?',
    a: 'In your own installation on your own hosting account. Uploads are stored outside the web root, results in your MariaDB database, and the Python engine runs on the same machine — nothing is sent to a third-party service.',
  },
  {
    q: 'What is still being built?',
    a: 'The optimisation engine, the cutting-plan result model and the health/diagnostics layer are live. Spreadsheet import (header detection, column classification, value normalisation) and PDF/Excel export are in build; until they ship, the workspace shows exactly that instead of pretending otherwise.',
  },
  {
    q: 'Do we need to install anything?',
    a: 'For your own installation: PHP 8.2+, Python 3.11+ with OR-Tools and MariaDB — the setup script checks all three and tells you what is missing. The hosted version will need nothing but a browser.',
  },
];

const LIVE = [
  'Optimisation engine: column generation, pricing, integer master, repair',
  'Kerf / trim / reusable-offcut accounting with a proven-optimality label',
  'Engine health probe that starts Python and loads OR-Tools on every check',
  'Schema, migrations and an auditable result model',
];

const NEXT = [
  'Bar Bending Schedule import (.xlsx / .xlsm / .csv) with column mapping',
  'Project sharing, roles and per-account reuse thresholds',
  'Printable cutting plans (PDF) and Excel hand-off to the shear line',
];

function SectionHead({ eyebrow, title, lede }: { eyebrow: string; title: string; lede?: string }) {
  return (
    <div className="section-head">
      <span className="eyebrow">{eyebrow}</span>
      <h2>{title}</h2>
      {lede ? <p className="lede">{lede}</p> : null}
    </div>
  );
}

export function Landing() {
  return (
    <>
      <a className="skip-link" href="#main">
        Skip to content
      </a>
      <SiteHeader />

      <main id="main">
        {/* Hero ------------------------------------------------------------- */}
        <section className="hero">
          <div className="page hero__inner">
            <div className="hero__copy">
              <span className="pill">
                <span className="pill__dot" /> Early access · engine verified end to end
              </span>
              <h1>
                Fewer stock bars from the <em>Bar Bending Schedule</em> you already have.
              </h1>
              <p className="lede">
                Axumatic RebarCut turns a reinforcement schedule into cutting plans that use the
                smallest number of 6&nbsp;m or 12&nbsp;m bars — with kerf, trim and reusable offcuts
                accounted for, and a proven-optimality label you can defend to a client.
              </p>
              <div className="row">
                <AppLink to="/app" className="btn btn--brand">
                  Start calculating — no account needed
                  <IconArrow width={16} height={16} />
                </AppLink>
                <a className="btn btn--ghost" href="#benchmarks">
                  See the measured results
                </a>
              </div>
              <div className="hero__meta">
                <span>
                  <IconCheck width={15} height={15} /> No worker process, no VPS
                </span>
                <span>
                  <IconCheck width={15} height={15} /> Plans stored and reproducible
                </span>
                <span>
                  <IconCheck width={15} height={15} /> Self-hosted on your own server
                </span>
              </div>
            </div>
            <PlanPreview />
          </div>
        </section>

        {/* Proof strip ----------------------------------------------------- */}
        <section className="strip" aria-label="Measured results">
          <div className="page">
            <div className="strip__inner">
              <div className="strip__cell">
                <strong>98.75 %</strong>
                <span>steel utilisation on 9,998 pieces</span>
              </div>
              <div className="strip__cell">
                <strong>2.85 s</strong>
                <span>to a proven-optimal plan</span>
              </div>
              <div className="strip__cell">
                <strong>616 / 616</strong>
                <span>randomised trials matching an exact MIP</span>
              </div>
              <div className="strip__cell">
                <strong>0</strong>
                <span>background workers required</span>
              </div>
            </div>
          </div>
        </section>

        {/* How it works ---------------------------------------------------- */}
        <section className="section" id="how">
          <div className="page">
            <SectionHead
              eyebrow="How it works"
              title="Three steps between a schedule and a cut list"
              lede="The engine is deliberately boring to operate: one job file in, one validated result file out, stored in your database. Everything else is bookkeeping around that."
            />
            <div className="steps">
              <article className="step">
                <h3>Bring the schedule</h3>
                <p>
                  Drop in the BBS workbook your site already issues. Sheets, header row and columns
                  are detected and proposed, not guessed silently — you confirm the mapping before
                  anything is cut.
                </p>
                <span className="step__note">
                  <IconClock width={13} height={13} /> Import in build
                </span>
              </article>
              <article className="step">
                <h3>Group and solve</h3>
                <p>
                  Demand is grouped by diameter and grade with a stock length per group. The solver
                  prices cutting patterns, solves the integer master, and stops with a labelled
                  result inside the time budget.
                </p>
                <span className="step__note step__note--ready">
                  <IconCheck width={13} height={13} /> Engine live
                </span>
              </article>
              <article className="step">
                <h3>Read and cut</h3>
                <p>
                  Bars, patterns, remainders and the reusable-offcut list — with every piece traced
                  to its schedule row, so the plan survives a site query.
                </p>
                <span className="step__note step__note--ready">
                  <IconCheck width={13} height={13} /> Result model live
                </span>
              </article>
            </div>
          </div>
        </section>

        {/* Capabilities ---------------------------------------------------- */}
        <section className="section section--canvas" id="features">
          <div className="page">
            <SectionHead
              eyebrow="Capabilities"
              title="What the engine actually does"
              lede="No invented features: each card below is implemented in the repository today, and the documentation says where the limits are."
            />
            <div className="features">
              {FEATURES.map(({ icon: Icon, title, body }) => (
                <article className="feature" key={title}>
                  <span className="feature__icon">
                    <Icon width={16} height={16} />
                  </span>
                  <h3>{title}</h3>
                  <p>{body}</p>
                </article>
              ))}
            </div>
          </div>
        </section>

        {/* Benchmarks ------------------------------------------------------ */}
        <section className="section" id="benchmarks">
          <div className="page bench">
            <div>
              <SectionHead
                eyebrow="Measured, not promised"
                title="Numbers from the repository's own benchmark runs"
                lede="Every row is a repeatable instance generated by the project's benchmark script, with the stock length, kerf and reuse threshold recorded alongside it."
              />
              <div className="table-scroll">
                <table className="table">
                  <thead>
                    <tr>
                      <th scope="col">Instance</th>
                      <th scope="col">Solve</th>
                      <th scope="col">Utilisation</th>
                      <th scope="col">Bars</th>
                    </tr>
                  </thead>
                  <tbody>
                    {BENCH_ROWS.map((row) => (
                      <tr key={row.name}>
                        <td>{row.name}</td>
                        <td className="num">{row.time}</td>
                        <td className="num table__good">{row.util}</td>
                        <td className="num">{row.bars}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <p className="muted" style={{ fontSize: '0.8rem', marginTop: 10 }}>
                All four returned <strong>PROVEN_OPTIMAL</strong>: the bar count matched the computed
                lower bound, so no plan can use fewer bars.
              </p>
            </div>

            <div className="stack">
              <div className="note">
                <strong>Reference machine</strong>
                2 vCPU Linux sandbox, CPython 3.11.2, OR-Tools 9.15.6755, single process, no GPU.
                Stock 12,000 mm, kerf 5 mm, trim 20 mm, reusable offcut ≥ 1,000 mm. Your hardware
                will differ — the point is the shape of the curve, not the milliseconds.
              </div>
              <div className="note">
                <strong>Why the labels can be trusted</strong>
                616 randomised instances were solved both by this engine and by an exact
                mixed-integer model. Zero disagreements, and zero claims of optimality where the bar
                count did not match the lower bound.
              </div>
              <div className="note">
                <strong>Where a naive model dies</strong>
                We first tried item-to-bin mixed-integer programming. At 148 pieces it needed a
                10-second time limit and 22,052 binaries to reach only a feasible answer. Pattern
                generation reaches a proven optimum on 9,998 pieces in under three seconds.
              </div>
            </div>
          </div>
        </section>

        {/* Live vs next ---------------------------------------------------- */}
        <section className="section section--tight section--canvas" aria-labelledby="status-title">
          <div className="page">
            <div className="section-head">
              <span className="eyebrow eyebrow--muted">Build status</span>
              <h2 id="status-title">Live today, and what we are building next</h2>
              <p className="lede">
                An early-access product should say which half is which. This is the honest split as
                of the current build.
              </p>
            </div>
            <div className="grid-2">
              <div className="panel">
                <div className="panel__head">
                  <h2>Live</h2>
                  <span className="pill" style={{ marginLeft: 'auto' }}>
                    <span className="pill__dot" /> shipped
                  </span>
                </div>
                <div className="panel__body">
                  <div className="checklist">
                    {LIVE.map((item) => (
                      <div className="checklist__item" key={item}>
                        <span className="checklist__mark">
                          <IconCheck />
                        </span>
                        <span>{item}</span>
                      </div>
                    ))}
                  </div>
                </div>
              </div>
              <div className="panel">
                <div className="panel__head">
                  <h2>In build</h2>
                  <span className="pill" style={{ marginLeft: 'auto' }}>
                    <span className="pill__dot pill__dot--warn" /> next
                  </span>
                </div>
                <div className="panel__body">
                  <div className="checklist">
                    {NEXT.map((item) => (
                      <div className="checklist__item is-todo" key={item}>
                        <span className="checklist__mark checklist__mark--todo">
                          <IconPlus />
                        </span>
                        <span>{item}</span>
                      </div>
                    ))}
                  </div>
                </div>
              </div>
            </div>
          </div>
        </section>

        {/* Pricing --------------------------------------------------------- */}
        <section className="section" id="pricing">
          <div className="page">
            <SectionHead
              eyebrow="Plans"
              title="Free to start, with no account required"
              lede="Early access is free while import and export ship. There is no sign-up, card, trial countdown and no per-solve metering to worry about."
            />
            <div className="pricing">
              <article className="plan-card">
                <div className="plan-card__head">
                  <span className="plan-card__name">Workshop</span>
                  <div className="plan-card__price">
                    Free <span>during early access</span>
                  </div>
                </div>
                <ul>
                  <li>
                    <IconCheck /> No account, immediate access
                  </li>
                  <li>
                    <IconCheck /> Pattern-based optimisation with optimality labels
                  </li>
                  <li>
                    <IconCheck /> Cutting plans on screen
                  </li>
                  <li className="is-off">
                    <IconCheck /> Excel / PDF export <em>— in build</em>
                  </li>
                </ul>
                <AppLink to="/app" className="btn btn--ghost btn--block">
                  Open the workspace
                </AppLink>
              </article>

              <article className="plan-card plan-card--featured">
                <div className="plan-card__head">
                  <span className="plan-card__name">Fabricator</span>
                  <div className="plan-card__price">
                    No account <span>required to start</span>
                  </div>
                </div>
                <ul>
                  <li>
                    <IconCheck /> Unlimited projects and optimisation runs
                  </li>
                  <li>
                    <IconCheck /> BBS import with header and column mapping
                  </li>
                  <li>
                    <IconCheck /> Printable plans and Excel hand-off
                  </li>
                  <li>
                    <IconCheck /> Private stock lengths, kerf and reuse thresholds
                  </li>
                  <li>
                    <IconCheck /> Stored, reproducible results with audit trail
                  </li>
                </ul>
                <a className="btn btn--primary btn--block" href="#faq">
                  Ask about early access
                </a>
              </article>

              <article className="plan-card">
                <div className="plan-card__head">
                  <span className="plan-card__name">Multi-site</span>
                  <div className="plan-card__price">
                    Talk to us <span>annual</span>
                  </div>
                </div>
                <ul>
                  <li>
                    <IconCheck /> Several yards, one schedule of record
                  </li>
                  <li>
                    <IconCheck /> Role separation for planners and checkers
                  </li>
                  <li>
                    <IconCheck /> Self-hosted install on your own cPanel account
                  </li>
                  <li>
                    <IconCheck /> Diagnostics and version pinning for audits
                  </li>
                </ul>
                <a className="btn btn--ghost btn--block" href="#faq">
                  Discuss requirements
                </a>
              </article>
            </div>
          </div>
        </section>

        {/* FAQ ------------------------------------------------------------- */}
        <section className="section section--tight section--canvas" id="faq">
          <div className="page">
            <SectionHead
              eyebrow="FAQ"
              title="The questions a planner asks first"
              lede="If something here is answered vaguely, it is because the feature is not built yet — tell us and we will say so plainly."
            />
            <div className="faq">
              {FAQ.map((item) => (
                <details className="faq__item" key={item.q}>
                  <summary>
                    {item.q}
                    <IconPlus width={16} height={16} />
                  </summary>
                  <div className="faq__body">{item.a}</div>
                </details>
              ))}
            </div>
          </div>
        </section>

        {/* CTA ------------------------------------------------------------- */}
        <section className="section section--tight">
          <div className="page">
            <div className="cta">
              <span className="eyebrow" style={{ color: 'rgb(255 255 255 / 72%)' }}>
                <IconBolt width={15} height={15} /> Start with one schedule
              </span>
              <h2>Run your next BBS through the engine and compare the bar count.</h2>
              <p>
                The workspace shows the engine’s live state, the plans you have produced and exactly
                what is still being built. No account is needed; your browser keeps this workspace private.
              </p>
              <div className="cta__actions">
                <AppLink to="/app" className="btn btn--primary">
                  Open the workspace
                  <IconArrow width={16} height={16} />
                </AppLink>
                <a className="btn btn--ghost" href="/api/health">
                  Inspect the engine health response
                </a>
              </div>
              <p style={{ fontSize: '0.8rem', display: 'flex', gap: 10, alignItems: 'center' }}>
                <IconAlert width={15} height={15} /> Plans are engineering aids: check them against
                the approved schedule before cutting.
              </p>
            </div>
          </div>
        </section>
      </main>

      <SiteFooter />
    </>
  );
}
