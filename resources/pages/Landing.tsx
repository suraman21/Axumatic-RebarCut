import { useLayoutEffect } from 'react';
import { AppLink } from '../components/MarketingChrome';
import { BrandMark } from '../components/Brand';
import {
  IconAlert,
  IconArrow,
  IconBars,
  IconBolt,
  IconChart,
  IconCheck,
  IconDoc,
  IconPlus,
  IconScissors,
  IconShield,
  IconUpload,
} from '../components/Icons';

const NAV = [
  { href: '#workflow', label: 'How it works' },
  { href: '#capabilities', label: 'Capabilities' },
  { href: '#results', label: 'Results' },
  { href: '#faq', label: 'FAQ' },
];

const REVEAL_SELECTOR = [
  '.landing-hero__copy',
  '.landing-hero__visual',
  '.landing-hero__bottom',
  '.landing-proof__grid',
  '.landing-section-head',
  '.landing-workflow__grid',
  '.landing-bento',
  '.landing-results__copy',
  '.landing-results__card',
  '.landing-faq__list',
  '.landing-cta__panel',
  '.landing-footer__top',
  '.landing-footer__bottom',
].join(',');

const LANDING_MOTION_CLASSES = [
  'landing-motion-left',
  'landing-motion-right',
  'landing-motion-zoom',
  'landing-motion-rise',
] as const;

function useLandingMotion(): void {
  useLayoutEffect(() => {
    const elements = Array.from(document.querySelectorAll<HTMLElement>(REVEAL_SELECTOR));
    const reduceMotion =
      typeof window.matchMedia === 'function' &&
      window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (reduceMotion || !('IntersectionObserver' in window)) {
      elements.forEach((element) => element.classList.add('is-visible'));
      return;
    }

    elements.forEach((element, index) => {
      element.classList.add(
        'landing-reveal-ready',
        LANDING_MOTION_CLASSES[index % LANDING_MOTION_CLASSES.length] ?? 'landing-motion-rise',
      );
      element.style.transitionDelay = `${(index % 4) * 70}ms`;
    });

    const observer = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          entry.target.classList.add('is-visible');
          observer.unobserve(entry.target);
        });
      },
      { threshold: 0.12, rootMargin: '0px 0px -36px 0px' },
    );

    elements.forEach((element) => observer.observe(element));

    return () => {
      observer.disconnect();
      elements.forEach((element) => {
        element.classList.remove('landing-reveal-ready');
        LANDING_MOTION_CLASSES.forEach((motionClass) => element.classList.remove(motionClass));
        element.style.transitionDelay = '';
      });
    };
  }, []);
}

const WORKFLOW = [
  {
    number: '01',
    icon: IconUpload,
    title: 'Bring the schedule',
    body: 'Upload the Bar Bending Schedule your site already uses. Excel, CSV and delimited text files stay in your workspace.',
    note: 'Excel · XLSM · CSV · TXT',
  },
  {
    number: '02',
    icon: IconChart,
    title: 'Check what was read',
    body: 'Review the sheets, columns and quantities before you solve. The mapping is visible, not a black box.',
    note: 'You stay in control',
  },
  {
    number: '03',
    icon: IconScissors,
    title: 'Take the cutting list',
    body: 'Generate a stock-bar plan with kerf, trim and reusable offcuts accounted for, then export it for the workshop.',
    note: 'Plan · export · verify',
  },
];

const FAQ = [
  {
    question: 'What can I bring into Axumatic?',
    answer:
      'A Bar Bending Schedule in Excel, CSV or delimited text form. The workspace helps you inspect the imported rows and confirm the mapping before a cutting plan is generated.',
  },
  {
    question: 'Does the plan account for kerf and offcuts?',
    answer:
      'Yes. Kerf, end trim, reusable offcuts and scrap are accounted for separately so the cutting list reconciles back to the stock you bought.',
  },
  {
    question: 'What does PROVEN_OPTIMAL mean?',
    answer:
      'The plan’s bar count matches a computed lower bound. If the engine cannot prove that bound, it uses a different status instead of presenting a heuristic as an optimum.',
  },
  {
    question: 'Can I check a plan before cutting?',
    answer:
      'Always. Axumatic is an engineering aid: compare the generated cutting list with your approved schedule and site requirements before any steel is cut.',
  },
];

const EXAMPLE_BARS = [
  { pieces: [30, 24, 18, 14], offcut: 14 },
  { pieces: [34, 25, 19, 12], offcut: 10 },
  { pieces: [38, 27, 21], offcut: 14 },
  { pieces: [25, 25, 25, 17], offcut: 8 },
];

function LandingHeader() {
  return (
    <header className="landing-header">
      <div className="landing-shell landing-header__inner">
        <a className="landing-brand" href="/" aria-label="Axumatic RebarCut — home">
          <BrandMark size={34} />
          <span>
            Axumatic <strong>RebarCut</strong>
          </span>
        </a>
        <nav className="landing-nav" aria-label="Landing page sections">
          {NAV.map((item) => (
            <a key={item.href} href={item.href}>
              {item.label}
            </a>
          ))}
        </nav>
        <AppLink to="/app" className="landing-button landing-button--small">
          Open workspace
          <IconArrow width={15} height={15} />
        </AppLink>
      </div>
    </header>
  );
}

function LandingPlanVisual() {
  return (
    <div
      className="landing-plan"
      role="img"
      aria-label="Illustrative cutting plan for a 104-piece footing schedule: 23 stock bars at 12 metres and 94.6 percent utilisation"
    >
      <div className="landing-plan__chrome">
        <span className="landing-plan__dots" aria-hidden="true">
          <i />
          <i />
          <i />
        </span>
        <span className="landing-plan__chrome-title">PLAN / FOOTING-02</span>
        <span className="landing-plan__optimal">
          <IconCheck width={12} height={12} /> OPTIMAL
        </span>
      </div>

      <div className="landing-plan__body">
        <div className="landing-plan__file">
          <span className="landing-plan__file-icon" aria-hidden="true">
            XLSX
          </span>
          <span className="landing-plan__file-name">
            <strong>footing-schedule.xlsx</strong>
            <small>104 pieces · Ø12 / Ø16</small>
          </span>
          <span className="landing-plan__checked">
            <IconCheck width={12} height={12} /> Checked
          </span>
        </div>

        <div className="landing-plan__stats">
          <div>
            <span>Pieces</span>
            <strong>104</strong>
          </div>
          <div>
            <span>Stock bars</span>
            <strong>23</strong>
          </div>
          <div>
            <span>Utilisation</span>
            <strong>
              94.6<small>%</small>
            </strong>
          </div>
        </div>

        <div className="landing-plan__bars" aria-hidden="true">
          <div className="landing-plan__bar-labels">
            <span>Cutting pattern</span>
            <span>12 000 mm</span>
          </div>
          {EXAMPLE_BARS.map((bar, index) => (
            <div className="landing-plan__bar-row" key={index}>
              <span>B{String(index + 1).padStart(2, '0')}</span>
              <div className="landing-plan__bar">
                {bar.pieces.map((piece, pieceIndex) => (
                  <i
                    key={pieceIndex}
                    className={
                      pieceIndex % 2 === 0
                        ? 'landing-plan__piece'
                        : 'landing-plan__piece landing-plan__piece--alt'
                    }
                    style={{ flex: `${piece} 1 0` }}
                  />
                ))}
                <i className="landing-plan__offcut" style={{ flex: `${bar.offcut} 1 0` }} />
              </div>
            </div>
          ))}
        </div>

        <div className="landing-plan__legend" aria-hidden="true">
          <span>
            <i className="landing-plan__legend-piece" /> Cut piece
          </span>
          <span>
            <i className="landing-plan__legend-offcut" /> Reusable offcut
          </span>
          <span>
            <i className="landing-plan__legend-kerf" /> Kerf / trim
          </span>
        </div>
      </div>

      <div className="landing-plan__float landing-plan__float--optimality">
        <IconShield width={18} height={18} />
        <span>
          <strong>Optimality checked</strong>
          <small>lower bound matched</small>
        </span>
      </div>
      <div className="landing-plan__float landing-plan__float--accounting">
        <IconScissors width={18} height={18} />
        <span>
          <strong>Every cut accounted for</strong>
          <small>kerf · trim · offcut</small>
        </span>
      </div>
    </div>
  );
}

function LandingFooter() {
  return (
    <footer className="landing-footer">
      <div className="landing-shell landing-footer__top">
        <div className="landing-footer__brand">
          <a className="landing-brand" href="/" aria-label="Axumatic RebarCut — home">
            <BrandMark size={32} />
            <span>
              Axumatic <strong>RebarCut</strong>
            </span>
          </a>
          <p>
            Reinforcement cutting optimisation for fabrication teams. Traceable schedules, clear
            cutting lists, and responsible planning.
          </p>
        </div>
        <div className="landing-footer__links">
          <div>
            <h2>Product</h2>
            <a href="#workflow">How it works</a>
            <a href="#capabilities">Capabilities</a>
            <a href="#results">Results</a>
          </div>
          <div>
            <h2>Workspace</h2>
            <AppLink to="/app">Open workspace</AppLink>
            <a href="/api/health">API health</a>
            <a href="https://github.com/suraman21/Axumatic-RebarCut">Source repository</a>
          </div>
        </div>
      </div>
      <div className="landing-shell landing-footer__bottom">
        <span>© {new Date().getFullYear()} Axumatic RebarCut. All rights reserved.</span>
        <span className="landing-footer__legal">
          <IconAlert width={14} height={14} /> Engineering decision support. Verify every plan against
          approved project specifications before fabrication.
        </span>
      </div>
    </footer>
  );
}

export function Landing() {
  useLandingMotion();

  return (
    <div className="landing-page">
      <a className="skip-link" href="#main">
        Skip to content
      </a>
      <LandingHeader />

      <main id="main">
        <section className="landing-hero">
          <div className="landing-shell landing-hero__grid">
            <div className="landing-hero__copy">
              <h1>
                <span className="landing-hero__title-line">From BBS</span>
                <span className="landing-hero__title-line">
                  to <em>bar count.</em>
                </span>
              </h1>
              <p className="landing-hero__lede">
                Turn your Bar Bending Schedule into a cutting plan you can inspect, export and
                defend—with kerf, trim and reusable offcuts accounted for.
              </p>
              <div className="landing-hero__actions">
                <AppLink to="/app" className="landing-button">
                  Start a cutting plan
                  <IconArrow width={17} height={17} />
                </AppLink>
                <a className="landing-button landing-button--text" href="#workflow">
                  See how it works <span aria-hidden="true">↓</span>
                </a>
              </div>
              <div className="landing-hero__tags">
                <span>
                  <IconCheck width={14} height={14} /> Excel, CSV & TXT
                </span>
                <span>
                  <IconCheck width={14} height={14} /> Pattern optimisation
                </span>
                <span>
                  <IconCheck width={14} height={14} /> Traceable plans
                </span>
              </div>
            </div>

            <div className="landing-hero__visual">
              <LandingPlanVisual />
            </div>
          </div>
          <div className="landing-shell landing-hero__bottom">
            <span>Built for the workshop, not the whiteboard.</span>
            <a href="#proof">
              See the reference run <span aria-hidden="true">↓</span>
            </a>
          </div>
        </section>

        <section className="landing-proof" id="proof" aria-label="Reference schedule results">
          <div className="landing-shell landing-proof__grid">
            <div className="landing-proof__intro">
              <span>REFERENCE SCHEDULE</span>
              <strong>One plan. Every number in view.</strong>
            </div>
            <div>
              <strong>104</strong>
              <span>pieces</span>
            </div>
            <div>
              <strong>23</strong>
              <span>12 m stock bars</span>
            </div>
            <div>
              <strong>94.6%</strong>
              <span>steel utilisation</span>
            </div>
          </div>
        </section>

        <section className="landing-section landing-workflow" id="workflow">
          <div className="landing-shell">
            <div className="landing-section-head">
              <div className="landing-kicker">
                <span aria-hidden="true" /> 01 / THE WORKFLOW
              </div>
              <h2>From site schedule to shear line.</h2>
              <p>
                A short, visible path from the file on your computer to a cutting list the workshop
                can use.
              </p>
            </div>
            <div className="landing-workflow__grid">
              {WORKFLOW.map(({ number, icon: Icon, title, body, note }) => (
                <article className="landing-step" key={number}>
                  <div className="landing-step__top">
                    <span className="landing-step__number">{number}</span>
                    <span className="landing-step__icon">
                      <Icon width={21} height={21} />
                    </span>
                  </div>
                  <h3>{title}</h3>
                  <p>{body}</p>
                  <span className="landing-step__note">{note}</span>
                </article>
              ))}
            </div>
          </div>
        </section>

        <section className="landing-section landing-capabilities" id="capabilities">
          <div className="landing-shell">
            <div className="landing-section-head landing-section-head--split">
              <div>
                <div className="landing-kicker">
                  <span aria-hidden="true" /> 02 / CAPABILITIES
                </div>
                <h2>Built around the way steel actually gets cut.</h2>
              </div>
              <p>
                The engine does the optimisation. You keep the context, the checks and the final
                decision.
              </p>
            </div>

            <div className="landing-bento">
              <article className="landing-capability landing-capability--wide">
                <div className="landing-capability__copy">
                  <span className="landing-capability__icon">
                    <IconChart width={21} height={21} />
                  </span>
                  <span className="landing-capability__eyebrow">PATTERN-BASED OPTIMISATION</span>
                  <h3>Find the pattern. Not just the next bar.</h3>
                  <p>
                    Column generation and an integer master search for a practical cutting pattern
                    across the whole schedule, rather than assigning pieces one at a time.
                  </p>
                </div>
                <div className="landing-pattern" aria-hidden="true">
                  <span>PATTERN / 12 m</span>
                  <div>
                    <i style={{ flex: '4 1 0' }} />
                    <i style={{ flex: '3 1 0' }} />
                    <i style={{ flex: '2 1 0' }} />
                    <i style={{ flex: '2 1 0' }} />
                    <i className="is-offcut" style={{ flex: '1 1 0' }} />
                  </div>
                  <small>pieces + kerf + trim + remainder = stock</small>
                </div>
              </article>

              <article className="landing-capability landing-capability--accent">
                <span className="landing-capability__icon">
                  <IconShield width={21} height={21} />
                </span>
                <span className="landing-capability__eyebrow">HONEST OPTIMALITY</span>
                <h3>A label you can defend.</h3>
                <p>
                  PROVEN_OPTIMAL is used only when the bar count matches a computed lower bound.
                  Otherwise, the result says so.
                </p>
                <span className="landing-capability__badge">
                  <IconCheck width={13} height={13} /> EVIDENCE, NOT A SLOGAN
                </span>
              </article>

              <article className="landing-capability">
                <span className="landing-capability__icon">
                  <IconBars width={21} height={21} />
                </span>
                <span className="landing-capability__eyebrow">MILLIMETRE ACCOUNTING</span>
                <h3>Know where the steel goes.</h3>
                <p>
                  Cut pieces, kerf, end trim, reusable offcuts and scrap are reported separately and
                  reconciled to the stock consumed.
                </p>
              </article>

              <article className="landing-capability">
                <span className="landing-capability__icon">
                  <IconDoc width={21} height={21} />
                </span>
                <span className="landing-capability__eyebrow">TRACEABLE BY DESIGN</span>
                <h3>Every piece points back to its row.</h3>
                <p>
                  Keep the source schedule, plan parameters and cutting list together, so a plan can
                  be reviewed and reproduced later.
                </p>
              </article>
            </div>
          </div>
        </section>

        <section className="landing-section landing-results" id="results">
          <div className="landing-shell landing-results__grid">
            <div className="landing-results__copy">
              <div className="landing-kicker">
                <span aria-hidden="true" /> 03 / MEASURED, NOT PROMISED
              </div>
              <h2>Proof in the plan, not just the pitch.</h2>
              <p>
                The project publishes repeatable benchmark instances alongside the solver. The
                numbers come with the instance, the stock length and the optimality result.
              </p>
              <a className="landing-text-link" href="#faq">
                Read the questions planners ask <IconArrow width={16} height={16} />
              </a>
            </div>
            <div className="landing-results__card">
              <div className="landing-results__card-head">
                <span>REFERENCE RUN / XXXL</span>
                <span className="landing-results__status">
                  <IconCheck width={12} height={12} /> PROVEN OPTIMAL
                </span>
              </div>
              <div className="landing-results__big">
                <strong>98.75%</strong>
                <span>steel utilisation</span>
              </div>
              <dl>
                <div>
                  <dt>Pieces</dt>
                  <dd>9,998</dd>
                </div>
                <div>
                  <dt>Stock bars</dt>
                  <dd>2,319</dd>
                </div>
                <div>
                  <dt>Solve time</dt>
                  <dd>2.85 s</dd>
                </div>
              </dl>
              <p>
                Single-group benchmark · 12 stock lengths · kerf, trim and reuse threshold recorded
                with the run.
              </p>
            </div>
          </div>
        </section>

        <section className="landing-section landing-faq" id="faq">
          <div className="landing-shell landing-faq__grid">
            <div className="landing-section-head">
              <div className="landing-kicker">
                <span aria-hidden="true" /> 04 / FAQ
              </div>
              <h2>The questions before the first cut.</h2>
              <p>Straight answers about the input, the accounting and the claims.</p>
            </div>
            <div className="landing-faq__list">
              {FAQ.map((item) => (
                <details key={item.question}>
                  <summary>
                    {item.question}
                    <IconPlus width={17} height={17} />
                  </summary>
                  <p>{item.answer}</p>
                </details>
              ))}
            </div>
          </div>
        </section>

        <section className="landing-cta">
          <div className="landing-shell">
            <div className="landing-cta__panel">
              <div>
                <div className="landing-kicker landing-kicker--light">
                  <IconBolt width={15} height={15} /> YOUR NEXT SCHEDULE
                </div>
                <h2>Make the next bar count.</h2>
                <p>Open the workspace, bring in a BBS and inspect the plan before it reaches the floor.</p>
              </div>
              <div className="landing-cta__actions">
                <AppLink to="/app" className="landing-button landing-button--light">
                  Open the workspace <IconArrow width={17} height={17} />
                </AppLink>
                <span>
                  <IconAlert width={14} height={14} /> Always verify against your approved schedule.
                </span>
              </div>
            </div>
          </div>
        </section>
      </main>

      <LandingFooter />
    </div>
  );
}
