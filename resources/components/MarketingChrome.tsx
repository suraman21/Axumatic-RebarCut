import { useEffect, useState } from 'react';
import { Brand } from './Brand';

const NAV = [
  { href: '#how', label: 'How it works' },
  { href: '#features', label: 'Capabilities' },
  { href: '#benchmarks', label: 'Benchmarks' },
  { href: '#pricing', label: 'Plans' },
  { href: '#faq', label: 'FAQ' },
];

/** Client-side link that keeps the marketing page fast but updates the URL. */
export function AppLink({
  to,
  className,
  children,
  onClick,
}: {
  to: string;
  className?: string;
  children: React.ReactNode;
  onClick?: () => void;
}) {
  return (
    <a
      href={to}
      className={className}
      onClick={(event) => {
        event.preventDefault();
        onClick?.();
        window.history.pushState({}, '', to);
        window.dispatchEvent(new PopStateEvent('popstate'));
        window.scrollTo({ top: 0 });
      }}
    >
      {children}
    </a>
  );
}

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
        <Brand subtitle="Cutting optimisation" />
        <nav className="site-nav" aria-label="Sections">
          {NAV.map((item) => (
            <a key={item.href} href={item.href}>
              {item.label}
            </a>
          ))}
        </nav>
        <div className="site-header__actions">
          <a className="btn btn--quiet" href="/api/health">
            API status
          </a>
          <AppLink to="/sign-in" className="btn btn--quiet">
            Sign in
          </AppLink>
          <AppLink to="/app" className="btn btn--primary btn--sm">
            Open the workspace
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
            <Brand subtitle={undefined} />
            <p className="muted" style={{ marginTop: 12, fontSize: '0.88rem', maxWidth: '34ch' }}>
              Cutting plans for reinforcement bar, generated from the Bar Bending Schedule your site
              already issues. Built in Addis Ababa for fabricators working to CES 101 and Grade 60.
            </p>
          </div>
          <div>
            <h4>Product</h4>
            <ul>
              <li>
                <a href="#features">Capabilities</a>
              </li>
              <li>
                <a href="#benchmarks">Benchmarks</a>
              </li>
              <li>
                <a href="#pricing">Plans</a>
              </li>
              <li>
                <AppLink to="/app">Workspace</AppLink>
              </li>
            </ul>
          </div>
          <div>
            <h4>Developers</h4>
            <ul>
              <li>
                <a href="/api/health">/api/health</a>
              </li>
              <li>
                <a href="/api/error-catalog">/api/error-catalog</a>
              </li>
              <li>
                <a href="https://github.com/suraman21/Axumatic-RebarCut">Source repository</a>
              </li>
            </ul>
          </div>
          <div>
            <h4>Status</h4>
            <ul>
              <li>Early access build</li>
              <li>Engine: OR-Tools 9.15</li>
              <li>Engine probe runs on every health check</li>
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
