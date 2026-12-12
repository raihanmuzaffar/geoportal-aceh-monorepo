import MapView from '../../components/map/MapView';

export default function WebGisPage() {
  return (
    <section
      aria-labelledby="webgis-heading"
      className="relative overflow-hidden border-b border-line"
    >
      <h1 id="webgis-heading" className="sr-only">
        WebGIS Provinsi Aceh
      </h1>

      <div className="h-[calc(100dvh-64px)] min-h-[460px] md:h-[calc(100dvh-72px)]">
        <MapView height="100%" className="h-full rounded-none border-0" />
      </div>
    </section>
  );
}
