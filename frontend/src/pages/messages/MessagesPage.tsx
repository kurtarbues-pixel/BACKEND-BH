import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api, fetchAll } from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { Lease } from '../../types';
import { Panel } from '../../components/Common/Panel';
import { Field } from '../../components/Common/Field';
import { LoadingState, EmptyState, ErrorState } from '../../components/Common/States';
import { formatBusinessDateTime } from '../../utils/date';
import { formatSpaceIdentifier } from '../../utils/roomTerminology';

interface Conversation { id: number; lease_id: number; unread_count: number; lease?: { room?: { room_number: string; title: string } }; tenant?: { id: number; name: string }; landlord?: { id: number; name: string }; }
interface Message { id: number; sender_id: number; body: string; created_at: string; sender?: { name: string }; }
interface Details { conversation: Conversation; messages: Message[]; }
interface Props {
  announce: (message: string, kind?: 'success' | 'error' | 'warning' | 'info') => void;
  initialLeaseId?: number | null;
  onInitialConversationHandled?: () => void;
}

export const MessagesPage: React.FC<Props> = ({ announce, initialLeaseId, onInitialConversationHandled }) => {
  const { user } = useAuth();
  const [conversations, setConversations] = useState<Conversation[]>([]);
  const [leases, setLeases] = useState<Lease[]>([]);
  const [selected, setSelected] = useState<Details | null>(null);
  const [body, setBody] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [sending, setSending] = useState(false);
  const [selectedTenantByRoom, setSelectedTenantByRoom] = useState<Record<number, number | ''>>({});
  const sendingRef = useRef(false);
  const initialLeaseStarted = useRef<number | null>(null);
  const loadList = useCallback(async () => {
    try {
      const [rows, leaseRows] = await Promise.all([fetchAll<Conversation>('/conversations'), fetchAll<Lease>('/leases')]);
      setConversations(rows); setLeases(leaseRows);
    } catch (err: any) { setError(err.message || 'Could not load conversations.'); }
    finally { setLoading(false); }
  }, []);
  const openConversation = useCallback(async (id: number) => {
    try { const data = await api<Details>(`/conversations/${id}`); setSelected(data); await loadList(); }
    catch (err: any) { setError(err.message || 'Could not load messages.'); }
  }, [loadList]);
  useEffect(() => { void loadList(); const timer = window.setInterval(() => { void loadList(); }, 15000); return () => window.clearInterval(timer); }, [loadList]);
  useEffect(() => {
    if (!selected) return;
    const timer = window.setInterval(() => { void api<Details>(`/conversations/${selected.conversation.id}`).then(setSelected).catch(() => undefined); }, 8000);
    return () => window.clearInterval(timer);
  }, [selected?.conversation.id]);
  const start = useCallback(async (lease: Lease) => {
    try { const data = await api<Details>(`/leases/${lease.id}/conversation`, { method: 'POST' }); setSelected(data); await loadList(); }
    catch (err: any) { announce(err.message || 'Could not start conversation.', 'error'); }
  }, [announce, loadList]);
  useEffect(() => {
    if (!initialLeaseId || loading || initialLeaseStarted.current === initialLeaseId) return;
    initialLeaseStarted.current = initialLeaseId;
    const lease = leases.find((item) => item.id === initialLeaseId && ['active', 'ended'].includes(item.status));
    if (!lease) {
      if (!error) announce('No landlord conversation is available for that rental. Try opening Messages from your current rental.', 'info');
      onInitialConversationHandled?.();
      return;
    }
    void start(lease).finally(() => onInitialConversationHandled?.());
  }, [initialLeaseId, loading, leases, error, start, onInitialConversationHandled]);
  const sendMessage = async () => {
    if (!selected || !body.trim() || sendingRef.current) return;
    sendingRef.current = true;
    setSending(true);
    try { await api(`/conversations/${selected.conversation.id}/messages`, { method: 'POST', body: { body: body.trim() } }); setBody(''); await openConversation(selected.conversation.id); }
    catch (err: any) { announce(err.message || 'Message could not be sent.', 'error'); }
    finally { sendingRef.current = false; setSending(false); }
  };
  const submitMessage = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    void sendMessage();
  };
  const handleComposerKeyDown = (event: React.KeyboardEvent<HTMLTextAreaElement>) => {
    if (event.key !== 'Enter' || event.shiftKey || event.nativeEvent.isComposing) return;
    event.preventDefault();
    void sendMessage();
  };
  const otherName = (conversation: Conversation) => user?.role === 'tenant' ? conversation.landlord?.name : conversation.tenant?.name;
  const availableLeases = leases.filter((lease) => ['active', 'ended'].includes(lease.status));
  const landlordLeaseGroups = useMemo(() => {
    const grouped = new Map<number, Lease[]>();
    availableLeases.forEach((lease) => {
      const roomId = lease.room?.id ?? lease.room_id;
      const current = grouped.get(roomId) || [];
      current.push(lease);
      grouped.set(roomId, current);
    });
    return [...grouped.entries()].map(([roomId, roomLeases]) => ({
      roomId,
      roomLabel: roomLeases[0].room?.room_number
        ? `${formatSpaceIdentifier(roomLeases[0].room.room_number) || 'Room'} · ${roomLeases[0].room.title}`
        : roomLeases[0].room?.title || 'Rental room',
      leases: roomLeases,
    }));
  }, [availableLeases]);
  return <div className="feature-page messages-page">
    <div className="welcome-block"><div><h2>Messages</h2><p className="muted">Private conversations linked to your rental. New messages refresh automatically.</p></div></div>
    {loading ? <LoadingState /> : error ? <ErrorState error={error} retry={() => void loadList()} /> : <div className="messages-layout">
      <div className="messages-sidebar">
        <Panel title="Conversations" description="Unread counts update automatically.">
          <div className="conversation-list">
            {conversations.map((conversation) => <button type="button" key={conversation.id} className={`conversation-item ${selected?.conversation.id === conversation.id ? 'selected' : ''}`} onClick={() => void openConversation(conversation.id)}>
              <strong>{otherName(conversation) || 'Rental contact'}</strong>
              <span>{conversation.lease?.room?.room_number ? formatSpaceIdentifier(conversation.lease.room.room_number) : 'Room'} · {conversation.lease?.room?.title}</span>
              {conversation.unread_count > 0 && <b className="unread-count">{conversation.unread_count} unread</b>}
            </button>)}
            {!conversations.length && <EmptyState message="Your conversations will appear here." />}
          </div>
        </Panel>

        {(availableLeases.length > 0 || user?.role === 'landlord') && <Panel title="Start a conversation" description="Choose a rental contact to open or start a conversation.">
          <div className="start-conversation">
            {user?.role === 'landlord' ? landlordLeaseGroups.map((group) => group.leases.length === 1
              ? <button type="button" className="button secondary sm" key={group.roomId} onClick={() => void start(group.leases[0])}>
                  {conversations.some((conversation) => conversation.lease_id === group.leases[0].id) ? 'Open conversation' : 'Message'} · {group.leases[0].tenant?.name || 'Tenant'} · {group.roomLabel}
                </button>
              : <div className="landlord-tenant-picker" key={group.roomId}>
                  <Field label={`Choose tenant · ${group.roomLabel}`}>
                    <select aria-label={`Tenant for ${group.roomLabel}`} value={selectedTenantByRoom[group.roomId] ?? ''} onChange={(event) => setSelectedTenantByRoom((current) => ({ ...current, [group.roomId]: event.target.value ? Number(event.target.value) : '' }))}>
                      <option value="">Select a tenant</option>
                      {group.leases.map((lease) => <option value={lease.id} key={lease.id}>{lease.tenant?.name || 'Tenant'} · {lease.status === 'active' ? 'Current tenant' : 'Past tenant'}</option>)}
                    </select>
                  </Field>
                  <button type="button" className="button secondary sm" disabled={!selectedTenantByRoom[group.roomId]} onClick={() => {
                    const lease = group.leases.find((item) => item.id === selectedTenantByRoom[group.roomId]);
                    if (lease) void start(lease);
                  }}>{group.leases.some((lease) => lease.id === selectedTenantByRoom[group.roomId] && conversations.some((conversation) => conversation.lease_id === lease.id)) ? 'Open conversation' : 'Start conversation'}</button>
                </div>)
              : availableLeases.map((lease) => <button type="button" className="button secondary sm" key={lease.id} onClick={() => void start(lease)}>{lease.status === 'active' ? 'Message' : 'Contact'} · {lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'Room'}</button>)}
            {user?.role === 'landlord' && availableLeases.length === 0 && <EmptyState message="There are no active or ended tenant rentals to contact right now." />}
          </div>
        </Panel>}
      </div>

      <Panel title={selected ? `${otherName(selected.conversation) || 'Rental conversation'} · ${selected.conversation.lease?.room?.room_number ? formatSpaceIdentifier(selected.conversation.lease.room.room_number) : 'Room'}` : 'Message history'} description={selected ? 'Messages are saved to your rental record.' : 'Choose a conversation to view messages.'}>
        {selected ? <><div className="message-history" aria-live="polite">{selected.messages.map((message) => <div key={message.id} className={`message-bubble ${message.sender_id === user?.id ? 'mine' : ''}`}><span>{message.sender?.name || 'BoardEase user'}</span><p>{message.body}</p><small>{formatBusinessDateTime(message.created_at)}</small></div>)}{!selected.messages.length && <EmptyState message="No messages yet. Say hello." />}</div><form className="message-compose" onSubmit={submitMessage}><Field label="Your message"><textarea value={body} onChange={(event) => setBody(event.target.value)} onKeyDown={handleComposerKeyDown} enterKeyHint="send" maxLength={4000} rows={2} required placeholder="Write a message…" /></Field><button type="submit" className="button primary" disabled={sending || !body.trim()}>{sending ? 'Sending…' : 'Send'}</button></form></> : <EmptyState message="Start or select a conversation to get in touch." />}
      </Panel>
    </div>}
  </div>;
};
