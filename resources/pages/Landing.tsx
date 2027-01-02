import { AppLink, SiteFooter, SiteHeader } from '../components/MarketingChrome';
import { LandingBrandMark } from '../components/LandingBrand';
import {
  IconArrow,
  IconBolt,
  IconCheck,
  IconClock,
  IconLeaf,
  IconPlus,
  IconPlay,
  IconSliders,
  IconUpload,
} from '../components/Icons';

const STEPS = [
  {
    icon: IconUpload,
    title: 'Bring your schedule',
    body: 'Upload an Excel file or start a new project. We handle the rest.',
  },
  {
    icon: IconSliders,
    title: 'Optimise your steel',
    body: 'Get the most efficient plan with minimal waste.',
  },
  {
    icon: IconCheck,
    title: 'Check the cutting list',
    body: 'Review the plan and export in Excel, PDF or CSV.',
  },
];

const FEATURES = [
  'Private by default — your data stays yours',
  'Waste, accounted for — reduce cost',
  'Traceable by design — full transparency',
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
    <div className="reference-section-head">
      <span className="reference-eyebrow">{eyebrow}</span>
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

      <main id="main" className="reference-landing">
        <section className="reference-hero" aria-labelledby="landing-title">
          <div className="page reference-hero__inner">
            <div className="reference-hero__copy">
              <span className="reference-eyebrow">
                <IconBolt width={14} height={14} />
                Smart Rebar Optimisation
              </span>
              <h1 id="landing-title">
                Less waste.
                <span>Better cuts.</span>
              </h1>
              <p className="reference-hero__lede">
                Axumatic RebarCut turns your bar bending schedule into a clear, traceable cutting
                plan — right in your browser.
              </p>
              <div className="reference-hero__actions">
                <AppLink to="/app" className="btn reference-button reference-button--primary">
                  Open your workspace
                  <IconArrow width={17} height={17} />
                </AppLink>
                <a className="btn reference-button reference-button--secondary" href="#how">
                  <IconPlay width={14} height={14} />
                  See how it works
                </a>
              </div>
              <p className="reference-hero__assurance">
                <IconCheck width={15} height={15} />
                No account needed. Your workspace stays private.
              </p>
            </div>
            <div className="reference-hero__visual">
              <img
                src="/assets/images/hero-workspace.png"
                alt="Axumatic RebarCut dashboard showing stock bars, utilisation, saving time and export options"
              />
            </div>
          </div>
        </section>

        <section className="reference-proof" id="benchmarks" aria-label="Benchmark highlights">
          <div className="page reference-proof__inner">
            <div className="reference-proof__item">
              <span className="reference-proof__icon"><IconLeaf width={23} height={23} /></span>
              <div>
                <strong>98.75%</strong>
                <span>steel utilisation on a 20,000-piece benchmark</span>
              </div>
            </div>
            <div className="reference-proof__item">
              <span className="reference-proof__icon"><IconClock width={23} height={23} /></span>
              <div>
                <strong>2.85 s</strong>
                <span>to a proven-optimal plan</span>
              </div>
            </div>
            <div className="reference-proof__item">
              <span className="reference-proof__icon"><IconCheck width={23} height={23} /></span>
              <div>
                <strong>616 / 616</strong>
                <span>randomised tests passed on exact model</span>
              </div>
            </div>
          </div>
        </section>

        <section className="reference-section reference-how" id="how" aria-labelledby="how-title">
          <div className="page">
            <SectionHead
              id="how-title"
              eyebrow="How it works"
              title="From schedule to cutting list"
              body="A short, reliable path from the BBS your site already issues to a plan you can check."
            />
            <div className="reference-steps">
              {STEPS.map(({ icon: Icon, title, body }) => (
                <article className="reference-step" key={title}>
                  <span className="reference-step__icon"><Icon width={25} height={25} /></span>
                  <h3>{title}</h3>
                  <p>{body}</p>
                </article>
              ))}
            </div>
          </div>
        </section>

        <section
          className="reference-section reference-features"
          id="features"
          aria-labelledby="features-title"
        >
          <div className="page reference-features__inner">
            <div className="reference-features__copy">
              <span className="reference-eyebrow">
                <IconLeaf width={14} height={14} />
                Why RebarCut
              </span>
              <h2 id="features-title">
                Less friction.
                <span>More confidence.</span>
              </h2>
              <p className="reference-features__lede">
                The intelligent helper for rebar scheduling — simple, fast and reliable.
              </p>
              <ul className="reference-checklist">
                {FEATURES.map((feature) => (
                  <li key={feature}>
                    <span><IconCheck width={14} height={14} /></span>
                    {feature}
                  </li>
                ))}
              </ul>
              <AppLink to="/app" className="btn reference-button reference-button--primary">
                Open your workspace
                <IconArrow width={17} height={17} />
              </AppLink>
            </div>
            <div className="reference-features__visual">
              <img
                src="/assets/images/feature-rebar.png"
                alt="Bundle of steel rebar with a 97.3 percent utilisation rate card"
              />
            </div>
          </div>
        </section>

        <section className="reference-section reference-faq" id="faq" aria-labelledby="faq-title">
          <div className="page">
            <SectionHead
              id="faq-title"
              eyebrow="Got Questions?"
              title="Questions, answered simply"
              body="Find quick answers to common questions about Axumatic RebarCut."
            />
            <div className="reference-faq__list">
              {FAQ.map((item) => (
                <details className="reference-faq__item" key={item.q}>
                  <summary>
                    {item.q}
                    <IconPlus width={17} height={17} />
                  </summary>
                  <div className="reference-faq__body">{item.a}</div>
                </details>
              ))}
            </div>
          </div>
        </section>

        <section className="reference-final" aria-labelledby="landing-final-title">
          <div className="page">
            <div className="reference-final__card">
              <LandingBrandMark inverse size={76} />
              <div className="reference-final__copy">
                <h2 id="landing-final-title">
                  Make your next
                  <br />
                  schedule count.
                </h2>
                <p>Open a private workspace and turn your BBS into a cutting plan.</p>
              </div>
              <div className="reference-final__action">
                <AppLink to="/app" className="btn reference-button reference-button--light">
                  Open your workspace
                  <IconArrow width={17} height={17} />
                </AppLink>
                <span className="reference-final__note">
                  <IconCheck width={14} height={14} />
                  No account needed
                </span>
              </div>
            </div>
          </div>
        </section>
      </main>

      <SiteFooter />
    </>
  );
}
