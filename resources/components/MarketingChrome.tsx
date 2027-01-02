import { useEffect, useState } from 'react';
import { Brand } from './Brand';
import { AppLink } from './AppLink';

export { AppLink };

const NAV = [
  { href: '#how', label: 'How it works' },
  { href: '#features', label: 'Features' },
  { href: '#benchmarks', label: 'Results' },
  { href: '#faq', label: 'FAQ' },
];

export function SiteHeader() {
  const [elevated, setElevated] = useState(false);

  useEffect(() => {
    const onScroll = (): void => setElevated(window.scrollY > 8);
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
    return () => window.removeEventListener('scroll', onScroll);
  }, []);

  return (
    <header className={`site-header${elevated ? ' site-header--elevated' : ''}`}>
      <div className="page site-header__inner">
        <Brand />
        <nav className="site-nav" aria-label="Sections">
          {NAV.map((item) => (
            <a key={item.href} href={item.href}>
              {item.label}
            </a>
          ))}
        </nav>
        <div className="site-header__actions">
          <AppLink to="/app" className="btn btn--primary btn--sm site-header__cta">
            Open workspace
          </AppLink>
        </div>
      </div>
    </header>
  );
}

export function SiteFooter() {
  return (
    <footer className="site-footer">
      <div className="page">
        <div className="site-footer__grid">
          <div>
            <Brand />
            <p className="muted" style={{ marginTop: 12, fontSize: '0.88rem', maxWidth: '34ch' }}>
              Clearer cutting plans for reinforcement bar, built from the Bar Bending Schedule your
              site already issues.
            </p>
          </div>
          <div>
            <h4>Explore</h4>
            <ul>
              <li>
                <a href="#how">How it works</a>
              </li>
              <li>
                <a href="#features">Features</a>
              </li>
              <li>
                <a href="#benchmarks">Results</a>
              </li>
              <li>
                <AppLink to="/app">Workspace</AppLink>
              </li>
            </ul>
          </div>
          <div>
            <h4>Resources</h4>
            <ul>
              <li>
                <a href="/api/health">API status</a>
              </li>
              <li>
                <a href="/api/error-catalog">Error catalog</a>
              </li>
              <li>
                <a href="https://github.com/suraman21/Axumatic-RebarCut">Source repository</a>
              </li>
            </ul>
          </div>
          <div>
            <h4>Good to know</h4>
            <ul>
              <li>No account required</li>
              <li>Private browser workspaces</li>
              <li>Verify plans before cutting</li>
            </ul>
          </div>
        </div>

        <div className="site-footer__bottom">
          <span>© {new Date().getFullYear()} Axumatic RebarCut. All rights reserved.</span>
          <span>
            Plans are engineering aids — verify against your approved bar bending schedule before
            cutting.
          </span>
        </div>
      </div>
    </footer>
  );
}
