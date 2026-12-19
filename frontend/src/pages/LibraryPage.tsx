import { useEffect, useRef, useState, type FormEvent } from 'react';
import { apiCall } from '../lib/api';
import type {
  AssetDetail,
  BootstrapData,
  LibraryFilters,
  LibraryItem,
  LibrarySearchResult,
} from '../lib/types';
import { useBootstrap } from '../hooks/useBootstrap';
import AssetPanel, { ACTION_LABELS } from './AssetPanel';

const PAGE_SIZE = 24;

interface FilterFormState {
  q: string;
  event: string;
  mediaType: string;
  person: string;
  action: string;
  sort: string;
}

const EMPTY_FORM: FilterFormState = {
  q: '',
  event: '',
  mediaType: '',
  person: '',
  action: '',
  sort: 'date_desc',
};

function toFilters(form: FilterFormState): LibraryFilters {
  const filters: LibraryFilters = {};
  const q = form.q.trim();
  if (q) {
    filters.q = q;
  }
  const eventId = Number(form.event.trim());
  if (form.event.trim() !== '' && Number.isFinite(eventId) && eventId > 0) {
    filters.event_id = eventId;
  }
  if (form.mediaType) {
    filters.media_type = form.mediaType;
  }
  const person = form.person.trim();
  if (person) {
    filters.person = person;
  }
  if (form.action) {
    filters.action = form.action;
  }
  if (form.sort) {
    filters.sort = form.sort;
  }
  return filters;
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

interface LibraryPageProps {
  bootstrap?: BootstrapData | null;
}

export default function LibraryPage({ bootstrap: bootstrapProp = null }: LibraryPageProps) {
  // Keeps the API client configured with the bootstrap CSRF token/plugin URL.
  useBootstrap(bootstrapProp);

  const [form, setForm] = useState<FilterFormState>(EMPTY_FORM);
  const [activeFilters, setActiveFilters] = useState<LibraryFilters>(() => toFilters(EMPTY_FORM));
  const [items, setItems] = useState<LibraryItem[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [searchReloadKey, setSearchReloadKey] = useState(0);

  const [selectedRef, setSelectedRef] = useState<number | null>(null);
  const [selectedAsset, setSelectedAsset] = useState<AssetDetail | null>(null);
  const [assetLoading, setAssetLoading] = useState(false);
  const [assetError, setAssetError] = useState<string | null>(null);

  const searchGenerationRef = useRef(0);
  const loadMoreRequestRef = useRef(0);
  const assetRequestRef = useRef(0);

  useEffect(() => {
    let cancelled = false;
    const generation = ++searchGenerationRef.current;
    // Any previous page-2 request belongs to an older filter generation.
    loadMoreRequestRef.current += 1;
    setLoadingMore(false);

    async function loadFirstPage() {
      setLoading(true);
      setError(null);
      try {
        const result = await apiCall<LibrarySearchResult>('library.search', {
          filters: activeFilters,
          page: 1,
          per_page: PAGE_SIZE,
        });
        if (cancelled || generation !== searchGenerationRef.current) {
          return;
        }
        setItems(Array.isArray(result.items) ? result.items : []);
        setTotal(typeof result.total === 'number' ? result.total : 0);
        setPage(1);
      } catch (err) {
        if (cancelled || generation !== searchGenerationRef.current) {
          return;
        }
        setItems([]);
        setTotal(0);
        setPage(1);
        setError(errorMessage(err, 'Could not load the library.'));
      } finally {
        if (!cancelled && generation === searchGenerationRef.current) {
          setLoading(false);
        }
      }
    }

    void loadFirstPage();
    return () => {
      cancelled = true;
    };
  }, [activeFilters, searchReloadKey]);

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setActiveFilters(toFilters(form));
  }

  function handleClear() {
    setForm(EMPTY_FORM);
    setActiveFilters(toFilters(EMPTY_FORM));
  }

  async function handleLoadMore() {
    if (loadingMore || loading) {
      return;
    }
    const generation = searchGenerationRef.current;
    const requestId = ++loadMoreRequestRef.current;
    const filtersSnapshot = activeFilters;
    const nextPage = page + 1;
    setLoadingMore(true);
    try {
      const result = await apiCall<LibrarySearchResult>('library.search', {
        filters: filtersSnapshot,
        page: nextPage,
        per_page: PAGE_SIZE,
      });
      if (generation !== searchGenerationRef.current || requestId !== loadMoreRequestRef.current) {
        return;
      }
      setItems((current) => {
        const filteredCurrent = current;
        const seen = new Set(filteredCurrent.map((item) => item.ref));
        const additions = (result.items ?? []).filter((item) => !seen.has(item.ref));
        return [...filteredCurrent, ...additions];
      });
      setTotal((current) => (typeof result.total === 'number' ? result.total : current));
      setPage(nextPage);
    } catch (err) {
      if (generation !== searchGenerationRef.current || requestId !== loadMoreRequestRef.current) {
        return;
      }
      setError(errorMessage(err, 'Could not load more assets.'));
    } finally {
      if (requestId === loadMoreRequestRef.current) {
        setLoadingMore(false);
      }
    }
  }

  async function openAsset(ref: number) {
    const requestId = ++assetRequestRef.current;
    setSelectedRef(ref);
    setSelectedAsset(null);
    setAssetError(null);
    setAssetLoading(true);
    try {
      const asset = await apiCall<AssetDetail>('library.asset', { ref });
      if (requestId !== assetRequestRef.current || !asset || asset.ref !== ref) {
        return;
      }
      setSelectedAsset(asset);
    } catch (err) {
      if (requestId !== assetRequestRef.current) {
        return;
      }
      setAssetError(errorMessage(err, 'Could not load this asset.'));
    } finally {
      if (requestId === assetRequestRef.current) {
        setAssetLoading(false);
      }
    }
  }

  function closeAsset() {
    assetRequestRef.current += 1;
    setSelectedRef(null);
    setSelectedAsset(null);
    setAssetError(null);
    setAssetLoading(false);
  }

  function handleAssetUpdated(updated: AssetDetail) {
    setSelectedAsset((current) => (current && current.ref === updated.ref ? updated : current));
    setItems((current) =>
      current.map((item) =>
        item.ref === updated.ref
          ? {
              ...item,
              title: updated.title,
              people: updated.people,
              actions: updated.actions,
              can_edit: updated.can_edit,
            }
          : item,
      ),
    );
  }

  const hasMore = items.length < total;

  return (
    <section className="hmcc-library" aria-labelledby="hmcc-library-heading">
      <div className="hmcc-library-heading-row">
        <div>
          <h1 id="hmcc-library-heading">Media Library</h1>
          <p className="hmcc-muted">
            Browse and search the final HMCC media library.
          </p>
        </div>
        {!loading && !error ? (
          <p className="hmcc-result-count" aria-live="polite">
            {total} {total === 1 ? 'asset' : 'assets'}
          </p>
        ) : null}
      </div>

      <form className="hmcc-filters" onSubmit={handleSubmit} aria-label="Library filters">
        <div className="hmcc-search-row">
          <input
            type="search"
            aria-label="Search library"
            placeholder="Search library"
            value={form.q}
            onChange={(event) => setForm((current) => ({ ...current, q: event.target.value }))}
          />
          <button type="submit" className="hmcc-button hmcc-button-primary">
            Search
          </button>
          <button type="button" className="hmcc-button" onClick={handleClear}>
            Clear
          </button>
        </div>

        <div className="hmcc-facet-row">
          <label className="hmcc-facet">
            <span>Event ID</span>
            <input
              type="number"
              min="1"
              value={form.event}
              onChange={(event) => setForm((current) => ({ ...current, event: event.target.value }))}
              placeholder="Any event"
            />
          </label>

          <label className="hmcc-facet">
            <span>Media type</span>
            <select
              value={form.mediaType}
              onChange={(event) =>
                setForm((current) => ({ ...current, mediaType: event.target.value }))
              }
            >
              <option value="">All media types</option>
              <option value="image">Image</option>
              <option value="video">Video</option>
              <option value="audio">Audio</option>
              <option value="document">Document</option>
              <option value="other">Other</option>
            </select>
          </label>

          <label className="hmcc-facet">
            <span>People tag</span>
            <input
              type="text"
              value={form.person}
              onChange={(event) => setForm((current) => ({ ...current, person: event.target.value }))}
              placeholder="Person name"
            />
          </label>

          <label className="hmcc-facet">
            <span>Action tag</span>
            <select
              value={form.action}
              onChange={(event) => setForm((current) => ({ ...current, action: event.target.value }))}
            >
              <option value="">All actions</option>
              {ACTION_LABELS.map((label) => (
                <option key={label} value={label}>
                  {label}
                </option>
              ))}
            </select>
          </label>

          <label className="hmcc-facet">
            <span>Sort</span>
            <select
              value={form.sort}
              onChange={(event) => setForm((current) => ({ ...current, sort: event.target.value }))}
            >
              <option value="date_desc">Newest first</option>
              <option value="date_asc">Oldest first</option>
              <option value="title_asc">Title A–Z</option>
              <option value="title_desc">Title Z–A</option>
            </select>
          </label>
        </div>
      </form>

      {loading ? (
        <p className="hmcc-state" role="status">
          Loading media…
        </p>
      ) : error ? (
        <div className="hmcc-state hmcc-error" role="alert">
          <p>{error}</p>
          <button
            type="button"
            className="hmcc-button"
            onClick={() => setSearchReloadKey((key) => key + 1)}
          >
            Try again
          </button>
        </div>
      ) : items.length === 0 ? (
        <div className="hmcc-empty">
          <h2>No media matches your filters.</h2>
          <p className="hmcc-muted">Try a different search or clear the filters.</p>
        </div>
      ) : (
        <>
          <ul className="hmcc-grid" role="list" aria-label="Media results">
            {items.map((item) => (
              <li key={item.ref} className="hmcc-grid-item">
                <button
                  type="button"
                  className={`hmcc-card${selectedRef === item.ref ? ' hmcc-card-selected' : ''}`}
                  aria-label={`Open ${item.title || `asset ${item.ref}`}`}
                  onClick={() => void openAsset(item.ref)}
                >
                  <span className="hmcc-card-thumb">
                    <img src={item.thumb_url} alt="" loading="lazy" />
                    <span className="hmcc-card-badge">{item.media_type}</span>
                  </span>
                  <span className="hmcc-card-body">
                    <span className="hmcc-card-title">{item.title || `Asset #${item.ref}`}</span>
                    <span className="hmcc-card-meta">
                      {item.people.length > 0 ? item.people.join(', ') : `Ref ${item.ref}`}
                    </span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
          {hasMore ? (
            <div className="hmcc-load-more">
              <button
                type="button"
                className="hmcc-button"
                onClick={() => void handleLoadMore()}
                disabled={loadingMore}
              >
                {loadingMore ? 'Loading…' : 'Load more'}
              </button>
            </div>
          ) : null}
        </>
      )}

      {selectedRef !== null ? (
        <AssetPanel
          asset={selectedAsset}
          loading={assetLoading}
          error={assetError}
          onClose={closeAsset}
          onUpdated={handleAssetUpdated}
        />
      ) : null}
    </section>
  );
}
