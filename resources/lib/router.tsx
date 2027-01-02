import { useCallback, useEffect, useState } from 'react';

/**
 * A 30-line history router. The product is a landing page plus one application
 * shell, so React Router would be a dependency without a purpose: the PHP front
 * controller serves the same HTML for `/`, `/app` and `/app/*`, and this hook
 * decides what to render.
 */
export function useRoute(): [string, (path: string) => void] {
  const [path, setPath] = useState<string>(() => window.location.pathname);

  useEffect(() => {
    const onPop = (): void => setPath(window.location.pathname);
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  const navigate = useCallback((next: string) => {
    if (next === window.location.pathname) return;
    window.history.pushState({}, '', next);
    setPath(next);
    window.scrollTo({ top: 0, behavior: 'instant' as ScrollBehavior });
  }, []);

  return [path, navigate];
}
