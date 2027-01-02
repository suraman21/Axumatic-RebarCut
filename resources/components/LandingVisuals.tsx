import { LandingBrandMark } from './LandingBrand';
import { BrandWordmark } from './BrandGlyph';
import { IconChart, IconDownload, IconPrint } from './Icons';

const BARS = [
  { label: 'P6', width: '76%' },
  { label: 'P8', width: '88%' },
  { label: 'P10', width: '94%' },
  { label: 'P12', width: '90%' },
  { label: 'P14', width: '84%' },
];

export function WorkspacePreview() {
  return (
    <div
      className="workspace-preview"
      role="img"
      aria-label="Axumatic RebarCut dashboard showing stock bars, utilisation, saving time and CSV or print export options"
    >
      <img className="workspace-preview__background" src="/assets/images/rebar-hero.jpg" alt="" />
      <div className="workspace-preview__dashboard">
        <div className="workspace-preview__topbar">
          <span className="workspace-preview__dots" aria-hidden="true">
            <i /><i /><i />
          </span>
          <span className="workspace-preview__brand">
            <LandingBrandMark size={18} />
            <BrandWordmark />
          </span>
          <span className="workspace-preview__export">Export</span>
        </div>
        <div className="workspace-preview__panel">
          <div className="workspace-preview__panel-head">
            <strong>Stock bar: <span>12,000 mm</span></strong>
            <span>Lers : 1 · Ø12,016</span>
          </div>
          <div className="workspace-preview__bars">
            {BARS.map((bar) => (
              <div className="workspace-preview__bar-row" key={bar.label}>
                <span>{bar.label}</span>
                <div className="workspace-preview__bar-track">
                  <span style={{ width: bar.width }} />
                </div>
              </div>
            ))}
          </div>
        </div>
        <div className="workspace-preview__stats">
          <div><span>BARS</span><strong>219 <small>pcs</small></strong></div>
          <div><span>UTILISATION</span><strong>97.3%</strong></div>
          <div><span>SAVING TIME</span><strong>28%</strong></div>
        </div>
      </div>
      <div className="workspace-preview__export-card" aria-hidden="true">
        <div><IconDownload width={21} height={21} /><span>CSV</span></div>
        <div><IconPrint width={21} height={21} /><span>Print</span></div>
      </div>
    </div>
  );
}

export function FeatureVisual() {
  return (
    <div
      className="feature-visual"
      role="img"
      aria-label="High resolution bundle of steel rebar with a 97.3 percent utilisation rate card"
    >
      <img className="feature-visual__image" src="/assets/images/rebar-feature.jpg" alt="" />
      <div className="feature-visual__metric" aria-hidden="true">
        <span className="feature-visual__metric-icon"><IconChart width={23} height={23} /></span>
        <div>
          <strong>97.3%</strong>
          <span>Utilisation rate <b>↗</b></span>
        </div>
      </div>
    </div>
  );
}
