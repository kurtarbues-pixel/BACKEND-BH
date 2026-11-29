import React, { FormEvent, useCallback, useEffect, useState } from 'react';
import { api } from '../../api/client';
import { ActivityLog } from '../../types';
import { Panel } from '../../components/Common/Panel';
import { LoadingState, EmptyState, ErrorState } from '../../components/Common/States';
import { formatBusinessDateTime } from '../../utils/date';

interface ActivityFilters {
  search: string;
  actor: string;
  role: string;
  activity_type: string;
  date_from: string;
  date_to: string;
}

interface ActivityResponse {
  data: ActivityLog[];
  meta: { current_page: number; last_page: number; per_page: number; total: number; actions: string[] };
}

const emptyFilters: ActivityFilters = { search: '', actor: '', role: '', activity_type: '', date_from: '', date_to: '' };
const actionLabel = (action: string) => action.replace(/[._]/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

export const ActivityPage: React.FC = () => {
  const [logs, setLogs] = useState<ActivityLog[]>([]);
  const [actions, setActions] = useState<string[]>([]);
  const [filters, setFilters] = useState<ActivityFilters>(emptyFilters);
  const [appliedFilters, setAppliedFilters] = useState<ActivityFilters>(emptyFilters);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const loadLogs = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const params = new URLSearchParams({ page: String(page), per_page: '30' });
      Object.entries(appliedFilters).forEach(([key, value]) => {
        if (value.trim()) params.set(key, value.trim());
      });
      const response = await api<ActivityResponse>(`/admin/activity-logs?${params.toString()}`);
      setLogs(response.data || []);
      setActions(response.meta?.actions || []);
      setLastPage(response.meta?.last_page || 1);
      setTotal(response.meta?.total || 0);
    } catch (err: any) {
      setError(err.message || 'Failed to retrieve activity audit trail.');
    } finally {
      setLoading(false);
    }
  }, [appliedFilters, page]);

  useEffect(() => { void loadLogs(); }, [loadLogs]);

  const updateFilter = (key: keyof ActivityFilters, value: string) => setFilters((current) => ({ ...current, [key]: value }));
  const applyFilters = (event: FormEvent) => {
    event.preventDefault();
    setPage(1);
    setAppliedFilters({ ...filters });
  };
  const clearFilters = () => {
    setFilters(emptyFilters);
    setAppliedFilters(emptyFilters);
    setPage(1);
  };

  return (
    <div className="activity-page">
      <div className="welcome-block">
        <div>
          <h2>System Activity &amp; Audit Log</h2>
          <p className="muted">Review account, access, rental, and financial events. Login activity remains available in its own filter.</p>
        </div>
      </div>

      <Panel title="Find activity" description="Combine actor, role, event, text, and local date filters.">
        <form className="activity-filters" onSubmit={applyFilters}>
          <label><span>Search activity details</span><input type="search" value={filters.search} onChange={(event) => updateFilter('search', event.target.value)} placeholder="Action, target, or event details" /></label>
          <label><span>User</span><input type="search" value={filters.actor} onChange={(event) => updateFilter('actor', event.target.value)} placeholder="Name or email" /></label>
          <label><span>Role</span><select value={filters.role} onChange={(event) => updateFilter('role', event.target.value)}><option value="">All roles</option><option value="admin">Admin</option><option value="landlord">Landlord</option><option value="tenant">Tenant</option><option value="staff">Staff</option></select></label>
          <label><span>Activity type</span><select value={filters.activity_type} onChange={(event) => updateFilter('activity_type', event.target.value)}><option value="">Non-login activity</option><option value="login">Login activity (login and logout)</option><option value="all">All activity</option>{actions.filter((action) => !['auth.login', 'auth.logout'].includes(action)).map((action) => <option key={action} value={action}>{actionLabel(action)}</option>)}</select></label>
          <label><span>From date</span><input type="date" value={filters.date_from} onChange={(event) => updateFilter('date_from', event.target.value)} /></label>
          <label><span>To date</span><input type="date" value={filters.date_to} onChange={(event) => updateFilter('date_to', event.target.value)} /></label>
          <div className="activity-filter-actions"><button className="button primary" type="submit">Apply filters</button><button className="button secondary" type="button" onClick={clearFilters}>Clear</button></div>
        </form>
      </Panel>

      {loading ? <LoadingState message="Loading audit trail…" /> : error ? <ErrorState error={error} retry={() => void loadLogs()} /> : (
        <Panel title={`Activity events (${total.toLocaleString()})`} description={`Showing page ${page} of ${lastPage}. Most recent events appear first.`}>
          {logs.length === 0 ? <EmptyState message="No audit events match these filters. Login records have not been deleted; choose Login activity or All activity to include them." /> : (
            <div className="table-scroll">
              <table>
                <thead><tr><th>Timestamp</th><th>Actor</th><th>Role</th><th>Activity</th><th>Target</th><th>Details</th></tr></thead>
                <tbody>{logs.map((log) => {
                  const target = log.subject_type ? `${log.subject_type.split('\\').pop()}${log.subject_id ? ` #${log.subject_id}` : ''}` : '—';
                  return <tr key={log.id}>
                    <td className="timestamp-cell">{formatBusinessDateTime(log.created_at)}</td>
                    <td><strong>{log.user?.name || 'System / Guest'}</strong>{log.user?.email && <small className="cell-sub">{log.user.email}</small>}</td>
                    <td>{log.user?.role ? actionLabel(log.user.role) : 'System'}</td>
                    <td><span className="action-tag">{actionLabel(log.action)}</span></td>
                    <td>{target}</td>
                    <td className="details-cell">{log.properties ? <code className="json-code">{JSON.stringify(log.properties)}</code> : <span className="muted">—</span>}</td>
                  </tr>;
                })}</tbody>
              </table>
            </div>
          )}
          {total > 0 && <nav className="activity-pagination" aria-label="Audit log pages"><span>Page {page} of {lastPage} · {total.toLocaleString()} events</span><div><button type="button" className="button secondary sm" onClick={() => setPage(1)} disabled={page <= 1}>First</button><button type="button" className="button secondary sm" onClick={() => setPage((current) => Math.max(1, current - 1))} disabled={page <= 1}>Previous</button><button type="button" className="button secondary sm" onClick={() => setPage((current) => Math.min(lastPage, current + 1))} disabled={page >= lastPage}>Next</button><button type="button" className="button secondary sm" onClick={() => setPage(lastPage)} disabled={page >= lastPage}>Last</button></div></nav>}
        </Panel>
      )}
    </div>
  );
};
