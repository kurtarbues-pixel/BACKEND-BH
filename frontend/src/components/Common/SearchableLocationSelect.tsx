import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { LocationOption } from '../../utils/philippineLocations';

interface Props {
  id: string;
  label: string;
  placeholder: string;
  selectedCode: string;
  selectedName: string;
  options: LocationOption[];
  disabled?: boolean;
  loading?: boolean;
  error?: string;
  emptyMessage?: string;
  hint?: string;
  required?: boolean;
  onRetry?: () => void;
  onClear: () => void;
  onSelect: (option: LocationOption) => void;
}

export const SearchableLocationSelect: React.FC<Props> = ({
  id, label, placeholder, selectedCode, selectedName, options, disabled = false,
  loading = false, error, emptyMessage = 'No matching locations.', hint, required = true, onRetry, onClear, onSelect,
}) => {
  const [query, setQuery] = useState(selectedName);
  const [open, setOpen] = useState(false);
  const [activeIndex, setActiveIndex] = useState(0);
  const rootRef = useRef<HTMLDivElement>(null);
  const listRef = useRef<HTMLDivElement>(null);
  const [listPosition, setListPosition] = useState<React.CSSProperties>({});
  const listId = `${id}-options`;

  const filtered = useMemo(() => {
    const term = query.trim().toLocaleLowerCase();
    return term ? options.filter((item) => item.name.toLocaleLowerCase().includes(term)) : options;
  }, [options, query]);

  useEffect(() => {
    if (selectedName) setQuery(selectedName);
    else setQuery('');
  }, [selectedName]);

  useEffect(() => {
    const closeOutside = (event: PointerEvent) => {
      const target = event.target as Node;
      if (rootRef.current?.contains(target) || listRef.current?.contains(target)) return;
      setOpen(false);
    };
    document.addEventListener('pointerdown', closeOutside);
    return () => document.removeEventListener('pointerdown', closeOutside);
  }, []);

  useEffect(() => {
    if (!open || disabled) return;
    const updatePosition = () => {
      const rect = rootRef.current?.getBoundingClientRect();
      if (!rect) return;
      const gap = 5;
      const below = window.innerHeight - rect.bottom - gap - 8;
      const above = rect.top - gap - 8;
      const openAbove = below < 150 && above > below;
      const maxHeight = Math.max(90, Math.min(250, openAbove ? above : below));
      const top = openAbove ? Math.max(8, rect.top - gap - maxHeight) : Math.min(window.innerHeight - maxHeight - 8, rect.bottom + gap);
      setListPosition({ position: 'fixed', left: rect.left, top, width: rect.width, maxHeight, zIndex: 1200 });
    };
    updatePosition();
    window.addEventListener('resize', updatePosition);
    window.addEventListener('scroll', updatePosition, true);
    return () => {
      window.removeEventListener('resize', updatePosition);
      window.removeEventListener('scroll', updatePosition, true);
    };
  }, [open, disabled, filtered.length, loading, error]);

  const selectOption = (option: LocationOption) => {
    setQuery(option.name);
    setOpen(false);
    onSelect(option);
  };

  return (
    <div className="field location-field" ref={rootRef}>
      <label className="field-label" htmlFor={id}>{label}{required && <span className="field-required"> *</span>}</label>
      <div className="location-combobox-wrap">
        <input
          id={id}
          type="search"
          role="combobox"
          aria-autocomplete="list"
          aria-expanded={open}
          aria-controls={listId}
          aria-activedescendant={open && filtered[activeIndex] ? `${id}-option-${activeIndex}` : undefined}
          aria-invalid={Boolean(error)}
          autoComplete="off"
          required={required}
          disabled={disabled}
          placeholder={loading ? 'Loading locations…' : placeholder}
          value={query}
          onFocus={() => setOpen(true)}
          onChange={(event) => {
            setQuery(event.target.value);
            setActiveIndex(0);
            setOpen(true);
            if (selectedCode) onClear();
          }}
          onKeyDown={(event) => {
            if (event.key === 'Escape') setOpen(false);
            if (event.key === 'ArrowDown') {
              event.preventDefault();
              setOpen(true);
              setActiveIndex((index) => Math.min(index + 1, Math.max(filtered.length - 1, 0)));
            }
            if (event.key === 'ArrowUp') {
              event.preventDefault();
              setActiveIndex((index) => Math.max(index - 1, 0));
            }
            if (event.key === 'Enter' && open && filtered.length) {
              event.preventDefault();
              selectOption(filtered[activeIndex] || filtered[0]);
            }
          }}
        />
        <button type="button" className="location-combobox-toggle" aria-label={`Show ${label} options`} disabled={disabled} onClick={() => setOpen((value) => !value)}>⌄</button>
        {open && !disabled && createPortal(
          <div className="location-options" id={listId} role="listbox" aria-label={label} ref={listRef} style={listPosition}>
            {loading ? <p className="location-option-state">Loading locations…</p> : null}
            {!loading && error ? <p className="location-option-state" role="alert">{error}</p> : null}
            {!loading && error && onRetry && <button type="button" className="location-option-retry" onMouseDown={(event) => event.preventDefault()} onClick={onRetry}>Retry</button>}
            {!loading && !error && filtered.length === 0 ? <p className="location-option-state">{emptyMessage}</p> : null}
            {!loading && !error && filtered.map((option) => (
              <button
                type="button"
                role="option"
                aria-selected={option.code === selectedCode}
                id={`${id}-option-${filtered.indexOf(option)}`}
                key={option.code}
                onMouseEnter={() => setActiveIndex(filtered.indexOf(option))}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => selectOption(option)}
              >{option.name}</button>
            ))}
          </div>,
          document.body
        )}
      </div>
      {hint && !error && <small className="field-hint">{hint}</small>}
      {error && <small className="field-error" role="alert">{error}</small>}
    </div>
  );
};
