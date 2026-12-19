import { useEffect, useMemo, useState } from 'react';
import type { BootstrapCapabilities, BootstrapData } from './lib/api';
import LibraryPage from './pages/LibraryPage';
import EventsPage from './pages/EventsPage';

export interface NavItem {
  id: string;
  label: string;
}

export function buildNavItems(capabilities: BootstrapCapabilities): NavItem[] {
  const items: NavItem[] = [{ id: 'library', label: 'Library' }];
  if (capabilities.review) {
    items.push({ id: 'review', label: 'Review' });
  }
  if (capabilities.people) {
    items.push({ id: 'people', label: 'People' });
  }
  if (capabilities.actions) {
    items.push({ id: 'actions', label: 'Actions' });
  }
  return items;
}

function routeFromHash(): string {
  if (typeof window === 'undefined') {
    return 'library';
  }
  const hash = window.location.hash.replace(/^#/, '');
  if (hash === 'library' || hash === 'review' || hash === 'people' || hash === 'actions') {
    return hash;
  }
  return 'library';
}

interface AppProps {
  bootstrap?: BootstrapData | null;
}

export default function App({ bootstrap = null }: AppProps) {
  const capabilities: BootstrapCapabilities = bootstrap?.capabilities ?? {
    library: false,
    review: false,
    people: false,
    actions: false,
  };
  const navItems = useMemo(() => buildNavItems(capabilities), [capabilities]);
  const user = bootstrap?.user;
  const [route, setRoute] = useState<string>(() => routeFromHash());

  useEffect(() => {
    function onHashChange() {
      setRoute(routeFromHash());
    }
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, []);

  return (
    <div className="hmcc-shell">
      <header className="hmcc-header">
        <span className="hmcc-brand">HMCC Workspace</span>
        {user ? (
          <span className="hmcc-user">{user.fullname || user.username}</span>
        ) : null}
      </header>
      <nav className="hmcc-nav" aria-label="Primary">
        {navItems.map((item) => (
          <a
            key={item.id}
            className={`hmcc-nav-item${route === item.id ? ' hmcc-nav-item-active' : ''}`}
            href={`#${item.id}`}
          >
            {item.label}
          </a>
        ))}
      </nav>
      <main className="hmcc-main">
        {route === 'library' && capabilities.library ? (
          <LibraryPage bootstrap={bootstrap} />
        ) : route === 'review' && capabilities.review ? (
          <EventsPage bootstrap={bootstrap} />
        ) : (
          <p className="hmcc-placeholder">Select a workspace.</p>
        )}
      </main>
    </div>
  );
}
