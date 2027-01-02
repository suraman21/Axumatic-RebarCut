import { useCallback, useSyncExternalStore } from 'react';

export type RouteNavigate = (path: string, options?: { replace?: boolean }) => void;

const routeListeners = new Set<() => void>();
const pushStateListeners = new Set<() => void>();
const replaceStateListeners = new Set<() => void>();
let historyPatched = false;

type NavigationApi = {
  addEventListener: (type: 'currententrychange', listener: () => void) => void;
  removeEventListener: (type: 'currententrychange', listener: () => void) => void;
};

function getNavigation(): NavigationApi | undefined {
  return (window as Window & { navigation?: NavigationApi }).navigation;
}

function notifyRouteListeners(): void {
  for (const listener of [...routeListeners]) listener();
}

/**
 * Third-party widgets and other SPA integrations can change the URL without emitting popstate.
 * Observe those writes as well as native browser navigation. The wrappers are
 * chained with any existing patch, rather than replacing it.
 */
function ensureHistoryPatched(): void {
  if (historyPatched || typeof window === 'undefined') return;
  const pushState = window.history.pushState;
  const replaceState = window.history.replaceState;

  window.history.pushState = function (this: History, data: unknown, unused: string, url?: string | URL | null): void {
    pushState.call(this, data, unused, url);
    for (const listener of [...pushStateListeners]) listener();
  };
  window.history.replaceState = function (this: History, data: unknown, unused: string, url?: string | URL | null): void {
    replaceState.call(this, data, unused, url);
    for (const listener of [...replaceStateListeners]) listener();
  };
  historyPatched = true;
}

function subscribe(listener: () => void): () => void {
  if (typeof window === 'undefined') return () => {};

  routeListeners.add(listener);
  window.addEventListener('popstate', listener);
  window.addEventListener('hashchange', listener);

  // The Navigation API covers pushState/replaceState in supporting browsers.
  // Elsewhere, use the same history observer approach as embedded routers.
  const navigation = getNavigation();
  if (navigation) {
    navigation.addEventListener('currententrychange', listener);
  } else {
    ensureHistoryPatched();
    pushStateListeners.add(listener);
    replaceStateListeners.add(listener);
  }

  return () => {
    routeListeners.delete(listener);
    window.removeEventListener('popstate', listener);
    window.removeEventListener('hashchange', listener);
    navigation?.removeEventListener('currententrychange', listener);
    pushStateListeners.delete(listener);
    replaceStateListeners.delete(listener);
  };
}

function getPath(): string {
  return typeof window === 'undefined' ? '/' : window.location.pathname;
}

function getServerPath(): string {
  return '/';
}

/** Navigate without relying on a synthetic popstate event being heard. */
export function navigate(to: string, options?: { replace?: boolean }): void {
  if (typeof window === 'undefined') return;
  const url = new URL(to, window.location.href);
  if (url.origin !== window.location.origin) {
    window.location.assign(url.href);
    return;
  }

  const destination = `${url.pathname}${url.search}${url.hash}`;
  if (options?.replace) window.history.replaceState(window.history.state, '', destination);
  else window.history.pushState(window.history.state, '', destination);

  // Notify synchronously; native popstate is only for browser traversal.
  notifyRouteListeners();
}

/**
 * A small history router for the landing page and application shell. Reading
 * the URL through useSyncExternalStore also reconciles changes made by an
 * effect before this hook's subscription was installed.
 */
export function useRoute(): [string, RouteNavigate] {
  const path = useSyncExternalStore(subscribe, getPath, getServerPath);
  const go = useCallback<RouteNavigate>((next, options): void => {
    navigate(next, options);
    window.scrollTo({ top: 0, behavior: 'instant' as ScrollBehavior });
  }, []);

  return [path, go];
}
