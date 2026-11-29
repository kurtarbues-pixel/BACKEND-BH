import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api, fetchAll } from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { Lease } from '../../types';
import { Panel } from '../../components/Common/Panel';
import { Field } from '../../components/Common/Field';
import { LoadingState, EmptyState, ErrorState } from '../../components/Common/States';
import { StatusBadge } from '../../components/Common/StatusBadge';
import { formatBusinessDateTime } from '../../utils/date';
import { formatSpaceIdentifier } from '../../utils/roomTerminology';

interface MaintenanceItem {
  id: number; lease_id: number; title: string; category?: MaintenanceCategory | null; description: string; status: 'pending' | 'in_progress' | 'resolved'; priority?: string | null;
  created_at: string; photo_path?: string | null; photo_url?: string | null; lease?: { room?: { id?: number; room_number: string; title: string } };
  tenant?: { name: string }; landlord?: { name: string };
}
type MaintenanceCategory = 'plumbing' | 'electrical' | 'cleaning' | 'appliance' | 'structural' | 'other';
const maintenanceCategories: { value: MaintenanceCategory; label: string }[] = [
  { value: 'plumbing', label: 'Plumbing' },
  { value: 'electrical', label: 'Electrical' },
  { value: 'cleaning', label: 'Cleaning' },
  { value: 'appliance', label: 'Appliance' },
  { value: 'structural', label: 'Structural' },
  { value: 'other', label: 'Other' },
];
const categoryLabel = (category?: string | null) => maintenanceCategories.find((option) => option.value === category)?.label || 'Uncategorized';
type PhotoEdit = { file: File; previewUrl: string } | { remove: true };
interface Props { announce: (message: string, kind?: 'success' | 'error' | 'warning' | 'info') => void; }

export const MaintenancePage: React.FC<Props> = ({ announce }) => {
  const { user } = useAuth();
  const tenant = user?.role === 'tenant';
  const [items, setItems] = useState<MaintenanceItem[]>([]);
  const [leases, setLeases] = useState<Lease[]>([]);
  const [leaseId, setLeaseId] = useState('');
  const [title, setTitle] = useState('');
  const [category, setCategory] = useState<MaintenanceCategory>('other');
  const [description, setDescription] = useState('');
  const [search, setSearch] = useState('');
  const [roomFilter, setRoomFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('all');
  const [categoryFilter, setCategoryFilter] = useState('all');
  const [photo, setPhoto] = useState<File | null>(null);
  const [photoError, setPhotoError] = useState('');
  const [photoEdits, setPhotoEdits] = useState<Record<number, PhotoEdit>>({});
  const [photoEditErrors, setPhotoEditErrors] = useState<Record<number, string>>({});
  const [savingPhotoId, setSavingPhotoId] = useState<number | null>(null);
  const photoInputRef = useRef<HTMLInputElement>(null);
  const photoTargetRef = useRef<'new' | number>('new');
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const photoPreview = useMemo(() => photo ? URL.createObjectURL(photo) : '', [photo]);
  const roomOptions = useMemo(() => {
    const rooms = new Map<string, string>();
    items.forEach((item) => {
      const roomId = String(item.lease?.room?.id ?? item.lease_id);
      const label = [item.lease?.room?.title, formatSpaceIdentifier(item.lease?.room?.room_number)].filter(Boolean).join(' · ') || `Rental ${roomId}`;
      rooms.set(roomId, label);
    });
    return [...rooms.entries()].sort((a, b) => a[1].localeCompare(b[1]));
  }, [items]);
  const visibleItems = useMemo(() => {
    const query = search.trim().toLocaleLowerCase();
    return items.filter((item) => {
      const searchable = [item.tenant?.name, item.lease?.room?.title, item.lease?.room?.room_number, item.title, item.description]
        .filter(Boolean).join(' ').toLocaleLowerCase();
      return (!query || searchable.includes(query))
        && (roomFilter === 'all' || String(item.lease?.room?.id ?? item.lease_id) === roomFilter)
        && (statusFilter === 'all' || item.status === statusFilter)
        && (categoryFilter === 'all' || (categoryFilter === 'uncategorized' ? !item.category : item.category === categoryFilter));
    });
  }, [categoryFilter, items, roomFilter, search, statusFilter]);
  useEffect(() => () => { if (photoPreview) URL.revokeObjectURL(photoPreview); }, [photoPreview]);
  useEffect(() => () => {
    Object.values(photoEdits).forEach((edit) => { if ('previewUrl' in edit) URL.revokeObjectURL(edit.previewUrl); });
  }, [photoEdits]);

  const load = useCallback(async () => {
    setLoading(true); setError('');
    try {
      const [requests, leaseRows] = await Promise.all([fetchAll<MaintenanceItem>('/maintenance-requests'), tenant ? fetchAll<Lease>('/leases') : Promise.resolve([] as Lease[])]);
      setItems(requests); setLeases(leaseRows);
      setLeaseId((current) => current || String(leaseRows.find((lease) => lease.status === 'active')?.id || ''));
    } catch (err: any) { setError(err.message || 'Could not load maintenance requests.'); }
    finally { setLoading(false); }
  }, [tenant]);
  useEffect(() => { void load(); }, [load]);

  const submit = async (event: React.FormEvent) => {
    event.preventDefault(); if (!leaseId) return;
    setSaving(true);
    try {
      const form = new FormData(); form.append('lease_id', leaseId); form.append('title', title.trim()); form.append('category', category); form.append('description', description.trim());
      if (photo) form.append('photo', photo);
      await api('/maintenance-requests', { method: 'POST', body: form });
      setTitle(''); setCategory('other'); setDescription(''); setPhoto(null); announce('Maintenance request submitted.'); await load();
    } catch (err: any) { announce(err.message || 'Could not submit the request.', 'error'); }
    finally { setSaving(false); }
  };
  const openPhotoPicker = (target: 'new' | number) => {
    photoTargetRef.current = target;
    photoInputRef.current?.click();
  };
  const selectPhoto = (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    const allowedMime = ['image/jpeg', 'image/png', 'image/webp'];
    const allowedName = /\.(jpe?g|png|webp)$/i.test(file.name);
    if ((!allowedMime.includes(file.type) && !(file.type === '' && allowedName)) || !allowedName) {
      const message = 'Choose a JPG, PNG, or WebP image.';
      if (photoTargetRef.current === 'new') setPhotoError(message);
      else setPhotoEditErrors((current) => ({ ...current, [photoTargetRef.current as number]: message }));
      announce('Choose a JPG, PNG, or WebP image.', 'error');
      return;
    }
    if (file.size > 4 * 1024 * 1024) {
      const message = 'Photo must be 4 MB or smaller.';
      if (photoTargetRef.current === 'new') setPhotoError(message);
      else setPhotoEditErrors((current) => ({ ...current, [photoTargetRef.current as number]: message }));
      announce('Photo must be 4 MB or smaller.', 'error');
      return;
    }
    const target = photoTargetRef.current;
    if (target === 'new') { setPhotoError(''); setPhoto(file); }
    else {
      setPhotoEditErrors((current) => { const next = { ...current }; delete next[target]; return next; });
      const previous = photoEdits[target];
      if (previous && 'previewUrl' in previous) URL.revokeObjectURL(previous.previewUrl);
      setPhotoEdits((current) => ({ ...current, [target]: { file, previewUrl: URL.createObjectURL(file) } }));
    }
  };
  const clearNewPhoto = () => { setPhoto(null); setPhotoError(''); };
  const savePhotoEdit = async (item: MaintenanceItem) => {
    const edit = photoEdits[item.id];
    if (!edit) return;
    setSavingPhotoId(item.id);
    try {
      const form = new FormData();
      if ('file' in edit) form.append('photo', edit.file);
      else form.append('remove_photo', '1');
      form.append('_method', 'PATCH');
      await api(`/maintenance-requests/${item.id}`, { method: 'POST', body: form });
      if ('previewUrl' in edit) URL.revokeObjectURL(edit.previewUrl);
      setPhotoEdits((current) => { const next = { ...current }; delete next[item.id]; return next; });
      announce('Maintenance photo updated.');
      await load();
    } catch (err: any) { announce(err.message || 'Could not update the maintenance photo.', 'error'); }
    finally { setSavingPhotoId(null); }
  };
  const changeStatus = async (item: MaintenanceItem, status: MaintenanceItem['status']) => {
    try { await api(`/maintenance-requests/${item.id}`, { method: 'PATCH', body: { status } }); announce('Request status updated.'); await load(); }
    catch (err: any) { announce(err.message || 'Could not update request.', 'error'); }
  };

  return <div className="feature-page">
    <div className="welcome-block"><div><h2>{tenant ? 'Maintenance requests' : 'Property maintenance'}</h2><p className="muted">{tenant ? 'Report an issue and follow its progress.' : 'Review maintenance issues for your leased rooms.'}</p></div></div>
    {tenant && <Panel title="Report a problem" description="Share enough detail to help your landlord respond."><form className="form-grid" onSubmit={submit}>
      <Field label="Rental / room" required><select value={leaseId} onChange={(event) => setLeaseId(event.target.value)} required><option value="">Choose your rental</option>{leases.filter((lease) => lease.status === 'active').map((lease) => <option key={lease.id} value={lease.id}>{lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'Room'} · {lease.room?.title}</option>)}</select></Field>
      <Field label="Issue" required><input value={title} onChange={(event) => setTitle(event.target.value)} maxLength={160} required placeholder="e.g. Leaking kitchen sink" /></Field>
      <Field label="Category" required><select value={category} onChange={(event) => setCategory(event.target.value as MaintenanceCategory)} required>{maintenanceCategories.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}</select></Field>
      <Field label="Description" required><textarea rows={4} value={description} onChange={(event) => setDescription(event.target.value)} maxLength={5000} required placeholder="Describe what happened and where." /></Field>
      <Field label="Photo (optional)" hint="JPG, PNG, or WebP, up to 4 MB" error={photoError}>
        <div className="maintenance-photo-picker">
          <input ref={photoInputRef} className="maintenance-file-input" type="file" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" onChange={selectPhoto} aria-label="Choose a maintenance photo" />
          <button type="button" className="button secondary sm" onClick={() => openPhotoPicker('new')}>{photo ? 'Replace Photo' : 'Choose Photo'}</button>
          {photo && <button type="button" className="button secondary sm" onClick={clearNewPhoto}>Remove</button>}
        </div>
        {photo && <span className="maintenance-file-name">{photo.name}</span>}
        {photoPreview && <img className="maintenance-preview" src={photoPreview} alt={`Selected photo preview: ${photo?.name || 'maintenance photo'}`} />}
      </Field>
      <div className="form-actions"><button className="button primary" disabled={saving || !leases.length}>{saving ? 'Submitting…' : 'Submit request'}</button></div>
      {!leases.some((lease) => lease.status === 'active') && !loading && <p className="muted">An active lease is required to submit a maintenance request.</p>}
    </form></Panel>}
    <Panel className="spaced-panel" title={tenant ? 'Your requests' : 'Requests'} description="Status updates are shared with the tenant.">
      {loading ? <LoadingState /> : error ? <ErrorState error={error} retry={() => void load()} /> : items.length ? <>
        <div className="maintenance-request-filters" aria-label="Filter maintenance requests">
          <label className="maintenance-request-search"><span>Search</span><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Tenant, room, or request description" /></label>
          <label><span>Room</span><select value={roomFilter} onChange={(event) => setRoomFilter(event.target.value)}><option value="all">All rooms</option>{roomOptions.map(([id, label]) => <option key={id} value={id}>{label}</option>)}</select></label>
          <label><span>Status</span><select value={statusFilter} onChange={(event) => setStatusFilter(event.target.value)}><option value="all">All statuses</option><option value="pending">Pending</option><option value="in_progress">In Progress</option><option value="resolved">Resolved</option></select></label>
          <label><span>Category</span><select value={categoryFilter} onChange={(event) => setCategoryFilter(event.target.value)}><option value="all">All categories</option>{maintenanceCategories.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}{items.some((item) => !item.category) && <option value="uncategorized">Uncategorized (existing)</option>}</select></label>
        </div>
        {visibleItems.length ? <div className="maintenance-list">{visibleItems.map((item) => <article className="maintenance-card" key={item.id}>
        <div className="maintenance-card-head"><div><div className="maintenance-request-title-row"><h3>{item.title}</h3><span className="maintenance-category-badge">{categoryLabel(item.category)}</span></div><p className="muted">{item.lease?.room?.title || 'Room'}{item.lease?.room?.room_number ? ` · ${formatSpaceIdentifier(item.lease.room.room_number)}` : ''}{!tenant && item.tenant?.name ? ` · ${item.tenant.name}` : ''}</p></div><StatusBadge status={item.status} /></div>
        <p>{item.description}</p>
        {(() => {
          const edit = photoEdits[item.id];
          const savedPhotoVisible = Boolean(item.photo_url) && !(edit && 'remove' in edit);
          const displayedUrl = edit && 'previewUrl' in edit ? edit.previewUrl : savedPhotoVisible ? item.photo_url : null;
          const displayedName = edit && 'file' in edit ? edit.file.name : item.photo_path?.split('/').pop();
          return <>
            {displayedUrl && <a href={edit ? undefined : item.photo_url || undefined} target={edit ? undefined : '_blank'} rel="noreferrer"><img className="maintenance-photo" src={displayedUrl} alt={`Photo for ${item.title}`} /></a>}
            {displayedName && ((edit && 'file' in edit) || (savedPhotoVisible && !edit)) && <span className="maintenance-file-name">{displayedName}</span>}
            {tenant && item.status === 'pending' && <div className="maintenance-photo-edit">
              <button type="button" className="button secondary sm" onClick={() => openPhotoPicker(item.id)}>{savedPhotoVisible || (edit && 'file' in edit) ? 'Replace Photo' : 'Choose Photo'}</button>
              {(savedPhotoVisible || (edit && 'file' in edit)) && !(edit && 'remove' in edit) && <button type="button" className="button secondary sm" onClick={() => {
                if (edit && 'previewUrl' in edit) URL.revokeObjectURL(edit.previewUrl);
                if (item.photo_url) setPhotoEdits((current) => ({ ...current, [item.id]: { remove: true } }));
                else setPhotoEdits((current) => { const next = { ...current }; delete next[item.id]; return next; });
              }}>Remove</button>}
              {edit && 'remove' in edit && <><span className="muted">Photo will be removed when saved.</span><button type="button" className="button secondary sm" onClick={() => setPhotoEdits((current) => { const next = { ...current }; delete next[item.id]; return next; })}>Undo Remove</button></>}
              {edit && <button type="button" className="button primary sm" disabled={savingPhotoId === item.id} onClick={() => void savePhotoEdit(item)}>{savingPhotoId === item.id ? 'Saving…' : 'Save Photo Changes'}</button>}
              {photoEditErrors[item.id] && <small className="field-error" role="alert">{photoEditErrors[item.id]}</small>}
            </div>}
          </>;
        })()}
        {item.priority && <span className="maintenance-priority-badge">Priority: {item.priority}</span>}
        <small className="muted">Submitted {formatBusinessDateTime(item.created_at)}</small>
        {!tenant && <Field label="Request status"><select value={item.status} onChange={(event) => void changeStatus(item, event.target.value as MaintenanceItem['status'])}><option value="pending">Pending</option><option value="in_progress">In Progress</option><option value="resolved">Resolved</option></select></Field>}
      </article>)}</div> : <div className="maintenance-filter-empty" role="status"><strong>No requests match these filters.</strong><span>Try a different room, status, category, or search term.</span><button type="button" className="button secondary sm" onClick={() => { setSearch(''); setRoomFilter('all'); setStatusFilter('all'); setCategoryFilter('all'); }}>Clear filters</button></div>}
      </> : <EmptyState title="No requests yet" message={tenant ? 'Maintenance requests you submit will appear here.' : 'Your tenants have not reported any issues.'} />}
    </Panel>
  </div>;
};
