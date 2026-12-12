import React, { useEffect, useRef, useState } from 'react';
import { Check, Globe, Layers, Map as MapIcon, Moon } from 'lucide-react';
import type { BasemapType } from './types';
import { BASEMAPS } from './types';

interface BasemapSwitcherProps {
  activeBasemap: BasemapType;
  onChangeBasemap: (id: BasemapType) => void;
}

const basemapOptions: Array<{ id: BasemapType; icon: React.ComponentType<{ className?: string }> }> = [
  { id: 'osm', icon: MapIcon },
  { id: 'satellite', icon: Globe },
  { id: 'dark', icon: Moon },
];

export const BasemapSwitcher: React.FC<BasemapSwitcherProps> = ({
  activeBasemap,
  onChangeBasemap,
}) => {
  const [isOpen, setIsOpen] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);
  const buttonRef = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (!isOpen) return;

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setIsOpen(false);
        buttonRef.current?.focus();
      }
    };

    const handlePointerDown = (event: MouseEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) {
        setIsOpen(false);
      }
    };

    document.addEventListener('keydown', handleKeyDown);
    document.addEventListener('mousedown', handlePointerDown);
    return () => {
      document.removeEventListener('keydown', handleKeyDown);
      document.removeEventListener('mousedown', handlePointerDown);
    };
  }, [isOpen]);

  return (
    <div ref={containerRef} className="relative z-[1000]">
      <button
        ref={buttonRef}
        type="button"
        onClick={() => setIsOpen((previous) => !previous)}
        aria-expanded={isOpen}
        aria-controls="basemap-options"
        title="Ganti peta dasar"
        className="flex min-h-11 items-center gap-2 rounded-geo border border-geoline bg-white px-3 text-xs font-medium text-navy shadow-sm hover:bg-shell sm:text-sm"
      >
        <Layers className="h-4 w-4 text-azure" aria-hidden="true" />
        <span className="hidden text-geoink-muted sm:inline">Peta dasar</span>
        <span className="font-semibold">{BASEMAPS[activeBasemap].name}</span>
      </button>

      {isOpen ? (
        <div
          id="basemap-options"
          className="absolute right-0 top-[calc(100%+8px)] w-[224px] rounded-geo border border-geoline bg-white p-1.5 shadow-geo"
        >
          <p className="border-b border-geoline px-2.5 pb-2 pt-1 text-xs font-semibold text-geoink-muted">
            Pilih peta dasar
          </p>
          {basemapOptions.map((option) => {
            const Icon = option.icon;
            const isActive = activeBasemap === option.id;
            return (
              <button
                key={option.id}
                type="button"
                onClick={() => {
                  onChangeBasemap(option.id);
                  setIsOpen(false);
                }}
                aria-current={isActive ? 'true' : undefined}
                className={`mt-1 flex min-h-11 w-full items-center gap-2.5 rounded-geo px-2.5 text-left text-sm ${
                  isActive ? 'bg-azure-soft font-semibold text-navy' : 'text-geoink hover:bg-shell'
                }`}
              >
                <Icon className={`h-4 w-4 ${isActive ? 'text-azure' : 'text-geoink-muted'}`} aria-hidden="true" />
                <span className="flex-1">{BASEMAPS[option.id].name}</span>
                {isActive ? <Check className="h-4 w-4 text-azure" aria-hidden="true" /> : null}
              </button>
            );
          })}
        </div>
      ) : null}
    </div>
  );
};

export default BasemapSwitcher;
