import { PlanPreview } from '../components/PlanPreview';
import { AppLink, SiteFooter, SiteHeader } from '../components/MarketingChrome';
import {
  IconArrow,
  IconCheck,
  IconDoc,
  IconPlus,
  IconScissors,
  IconShield,
  IconUpload,
} from '../components/Icons';

const STEPS = [
  {
    icon: IconUpload,
    title: 'Bring your schedule',
    body: 'Upload an Excel or CSV Bar Bending Schedule, then review the detected sheets, columns and rows.',
  },
  {
    icon: IconScissors,
    title: 'Optimise your steel',
    body: 'Set your stock length, kerf, trim and offcut rules, then generate a cutting plan.',
  },
  {
    icon: IconDoc,
    title: 'Check the cutting list',
    body: 'Review the bars, patterns and source-row traceability before taking the plan to the shear line.',
  },
];

const FEATURES = [
  {
    icon: IconShield,
    title: 'Private by default',
    body: 'Open immediately without an account. Your browser workspace is private to your session.',
  },
  {
    icon: IconScissors,
    title: 'Waste, accounted for',
    body: 'Kerf, trim, reusable offcuts and scrap are separated so you can see where the steel goes.',
  },
  {
    icon: IconDoc,
    title: 'Traceable by design',
    body: 'Every piece stays connected to its schedule row, making the result easier to review and audit.',
  },
];

const FAQ = [
  {
    q: 'Do I need an account?',
    a: 'No. Open the workspace and start immediately. Your browser keeps your anonymous workspace private; clearing that session starts a new workspace.',
  },
  {
    q: 'Which schedules can I upload?',
    a: 'You can bring .xlsx, .xlsm and .csv Bar Bending Schedules. Review the detected mapping and any flagged rows before running the optimisation.',
  },
  {
    q: 'Is my workspace shared?',
    a: 'No. The workspace is private to your browser session rather than a public catalogue. Ownership checks still apply to schedules, plans and exports.',
  },
  {
    q: 'How are optimality labels determined?',
    a: 'A plan is labelled PROVEN_OPTIMAL only when its bar count matches the computed lower bound. Otherwise it is labelled BEST_FOUND or FEASIBLE. Always verify the plan against your approved schedule before cutting.',
  },
];

function SectionHead({
  eyebrow,
  title,
  body,
  id,
}: {
  eyebrow: string;
  title: string;
  body: string;
  id: string;
}) {
  return (
    <div className="landing-section-head">
      <span className="landing-eyebrow">{eyebrow}</span>
      <h2 id={id}>{title}</h2>
      <p>{body}</p>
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

      <main id="main" className="landing-page">
        <section className="landing-hero" aria-labelledby="landing-title">
          <div className="page landing-hero__inner">
            <div className="landing-hero__copy">
              <span className="landing-eyebrow">Reinforcement cutting, simplified</span>
              <h1 id="landing-title">
                Less waste.
                <span>Better cuts.</span>
              </h1>
              <p className="landing-hero__lede">
                Axumatic RebarCut turns your Bar Bending Schedule into a clear, traceable cutting
                plan — right in your browser.
              </p>
              <div className="landing-hero__actions">
                <AppLink to="/app" className="btn landing-button landing-button--primary">
                  Open your workspace
                  <IconArrow width={18} height={18} />
                </AppLink>
                <a className="btn landing-button landing-button--secondary" href="#how">
                  See how it works
                </a>
              </div>
              <p className="landing-hero__assurance">
                <IconShield width={17} height={17} />
                No account needed. Your workspace stays private.
              </p>
            </div>
            <div className="landing-hero__visual">
              <PlanPreview />
            </div>
          </div>
        </section>

        <section className="landing-proof" id="benchmarks" aria-label="Benchmark highlights">
          <div className="page landing-proof__inner">
            <div className="landing-proof__item">
              <strong className="landing-proof__value">98.75%</strong>
              <span className="landing-proof__label">steel utilisation on a 9,998-piece benchmark</span>
            </div>
            <div className="landing-proof__item">
              <strong className="landing-proof__value">2.85 s</strong>
              <span className="landing-proof__label">to a proven-optimal plan</span>
            </div>
            <div className="landing-proof__item">
              <strong className="landing-proof__value">616 / 616</strong>
              <span className="landing-proof__label">randomised trials matched an exact model</span>
            </div>
          </div>
        </section>

        <section className="landing-section" id="how" aria-labelledby="how-title">
          <div className="page">
            <SectionHead
              id="how-title"
              eyebrow="How it works"
              title="From schedule to cutting list"
              body="A short, reviewable path from the BBS your site already issues to a plan you can check."
            />
            <div className="landing-steps">
              {STEPS.map(({ icon: Icon, title, body }, index) => (
                <article className="landing-step" key={title}>
                  <div className="landing-step__top">
                    <span className="landing-step__icon">
                      <Icon width={20} height={20} />
                    </span>
                    <span className="landing-step__number">0{index + 1}</span>
                  </div>
                  <h3>{title}</h3>
                  <p>{body}</p>
                </article>
              ))}
            </div>
          </div>
        </section>

        <section
          className="landing-section landing-section--muted"
          id="features"
          aria-labelledby="features-title"
        >
          <div className="page">
            <SectionHead
              id="features-title"
              eyebrow="Why RebarCut"
              title="Less friction. More confidence."
              body="The workspace keeps the important details close at hand, without getting in the way of the work."
            />
            <div className="landing-features">
              {FEATURES.map(({ icon: Icon, title, body }) => (
                <article className="landing-feature" key={title}>
                  <span className="landing-feature__icon">
                    <Icon width={20} height={20} />
                  </span>
                  <h3>{title}</h3>
                  <p>{body}</p>
                </article>
              ))}
            </div>
          </div>
        </section>

        <section className="landing-section" id="faq" aria-labelledby="faq-title">
          <div className="page">
            <SectionHead
              id="faq-title"
              eyebrow="Good to know"
              title="Questions, answered simply"
              body="The essentials before you open your first workspace."
            />
            <div className="landing-faq">
              {FAQ.map((item) => (
                <details className="landing-faq__item" key={item.q}>
                  <summary>
                    {item.q}
                    <IconPlus width={18} height={18} />
                  </summary>
                  <div className="landing-faq__body">{item.a}</div>
                </details>
              ))}
            </div>
          </div>
        </section>

        <section className="landing-final" aria-labelledby="landing-final-title">
          <div className="page landing-final__inner">
            <span className="landing-eyebrow">Ready when you are</span>
            <h2 id="landing-final-title">Make your next schedule count.</h2>
            <p>Open a private workspace and turn your first BBS into a cutting plan.</p>
            <AppLink to="/app" className="btn landing-button landing-button--primary">
              Open your workspace
              <IconArrow width={18} height={18} />
            </AppLink>
            <p className="landing-final__note">
              <IconCheck width={16} height={16} />
              No account needed
            </p>
          </div>
        </section>
      </main>

      <SiteFooter />
    </>
  );
}
