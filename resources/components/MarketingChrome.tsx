import { useEffect, useState } from 'react';
import { AppLink } from './AppLink';
import { IconArrow } from './Icons';
import { LandingBrand } from './LandingBrand';

export { AppLink };

const NAV = [
  { href: '/', label: 'Home', active: true },
  { href: '#features', label: 'Features' },
  { href: '#how', label: 'How it works' },
  { href: '#faq', label: 'FAQ' },
  { href: '#contact', label: 'Contact' },
];

function SocialIcons() {
  return (
    <div className="site-footer__social" aria-label="Social links">
      <a href="https://www.youtube.com" aria-label="YouTube">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
          <rect x="3" y="6" width="18" height="12" rx="4" />
          <path d="m10 9 5 3-5 3V9Z" fill="currentColor" stroke="none" />
        </svg>
      </a>
      <a href="https://github.com/suraman21/Axumatic-RebarCut" aria-label="GitHub">
        <svg viewBox="0 0 24 24" fill="currentColor">
          <path d="M12 2.8a9.2 9.2 0 0 0-2.9 17.9c.5.1.7-.2.7-.5v-1.7c-2.7.6-3.3-1.2-3.3-1.2-.4-1.2-1.1-1.5-1.1-1.5-.9-.6.1-.6.1-.6 1 .1 1.5 1 1.5 1 .9 1.5 2.3 1.1 2.9.8.1-.6.4-1.1.7-1.3-2.2-.3-4.5-1.1-4.5-4.8 0-1.1.4-2 1-2.7-.1-.3-.4-1.3.1-2.7 0 0 .8-.3 2.7 1a9.4 9.4 0 0 1 5 0c1.9-1.3 2.7-1 2.7-1 .5 1.4.2 2.4.1 2.7.6.7 1 1.6 1 2.7 0 3.7-2.3 4.5-4.5 4.8.4.3.7.9.7 1.9v2.8c0 .3.2.6.7.5A9.2 9.2 0 0 0 12 2.8Z" />
        </svg>
      </a>
      <a href="#contact" aria-label="Instagram">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
          <rect x="3.5" y="3.5" width="17" height="17" rx="5" />
          <circle cx="12" cy="12" r="4" />
          <circle cx="17.4" cy="6.7" r="1" fill="currentColor" stroke="none" />
        </svg>
      </a>
    </div>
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
    <header className={`site-header reference-header${elevated ? ' site-header--elevated' : ''}`}>
      <div className="page site-header__inner reference-header__inner">
        <LandingBrand />
        <nav className="site-nav" aria-label="Sections">
          {NAV.map((item) => (
            <a
              key={item.href}
              href={item.href}
              className={item.active ? 'site-nav__link site-nav__link--active' : 'site-nav__link'}
            >
              {item.label}
            </a>
          ))}
        </nav>
        <div className="site-header__actions">
          <AppLink to="/sign-in" className="btn btn--quiet">
            Sign in
          </AppLink>
          <AppLink to="/app" className="btn btn--primary btn--sm site-header__cta">
            Open your workspace
            <IconArrow width={14} height={14} />
          </AppLink>
        </div>
      </div>
    </header>
  );
}

export function SiteFooter() {
  return (
    <footer className="site-footer reference-footer" id="contact">
      <div className="page">
        <div className="site-footer__grid">
          <div>
            <LandingBrand />
            <p className="site-footer__tagline">Smarter planning. Stronger builds.</p>
          </div>
          <div>
            <h4>Product</h4>
            <ul>
              <li><a href="#features">Features</a></li>
              <li><a href="#how">How it works</a></li>
              <li><AppLink to="/app">Workspace</AppLink></li>
              <li><a href="#faq">FAQ</a></li>
            </ul>
          </div>
          <div>
            <h4>Resources</h4>
            <ul>
              <li><a href="https://github.com/suraman21/Axumatic-RebarCut/blob/main/docs/README.md">Documentation</a></li>
              <li><a href="/api/health">API status</a></li>
              <li><a href="#faq">Support</a></li>
              <li><a href="#contact">Contact</a></li>
            </ul>
          </div>
          <div>
            <h4>Company</h4>
            <ul>
              <li><a href="#features">About us</a></li>
              <li><a href="#faq">Privacy Policy</a></li>
              <li><a href="#faq">Terms of Service</a></li>
            </ul>
          </div>
          <SocialIcons />
        </div>

        <div className="site-footer__bottom">
          <span>© {new Date().getFullYear()} Axumatic. All rights reserved.</span>
        </div>
      </div>
    </footer>
  );
}
