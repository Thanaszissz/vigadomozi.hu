import { Component, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { AdminService, ShowtimeOccupancyReport } from '../../../../services/admin.service';
import { DateInputComponent } from '../../../../shared/date-time-inputs.component';

type Period = 'day' | 'week' | 'month' | 'year';

const MONTHS = ['január', 'február', 'március', 'április', 'május', 'június', 'július', 'augusztus', 'szeptember', 'október', 'november', 'december'];

/** Lement előadások a Riportok oldalon: terem, eladott / át nem vett / szabad helyek napi, heti, havi vagy éves bontásban. */
@Component({
  selector: 'app-showtime-occupancy-admin',
  standalone: true,
  imports: [CommonModule, FormsModule, DateInputComponent],
  templateUrl: './showtime-occupancy-admin.component.html',
  styleUrls: ['./showtime-occupancy-admin.component.css']
})
export class ShowtimeOccupancyAdminComponent implements OnInit {
  readonly periods: Array<{ value: Period; label: string }> = [
    { value: 'day', label: 'Napi' },
    { value: 'week', label: 'Heti' },
    { value: 'month', label: 'Havi' },
    { value: 'year', label: 'Éves' }
  ];

  period: Period = 'week';
  // Az időszak egy tetszőleges napja (a hét / hónap / év ebből adódik), yyyy-MM-dd
  anchor = this.fmt(new Date());

  loading = false;
  error = '';
  data: ShowtimeOccupancyReport | null = null;

  constructor(private admin: AdminService) {}

  ngOnInit(): void {
    this.load();
  }

  setPeriod(period: Period): void {
    if (this.period === period) return;
    this.period = period;
    this.load();
  }

  /** Előző / következő nap, hét, hónap, év. */
  shift(delta: number): void {
    const d = this.parse(this.anchor);
    switch (this.period) {
      case 'day': d.setDate(d.getDate() + delta); break;
      case 'week': d.setDate(d.getDate() + 7 * delta); break;
      case 'month': d.setMonth(d.getMonth() + delta, 1); break;
      case 'year': d.setFullYear(d.getFullYear() + delta, 0, 1); break;
    }
    this.anchor = this.fmt(d);
    this.load();
  }

  goToToday(): void {
    this.anchor = this.fmt(new Date());
    this.load();
  }

  onAnchorChange(value: string): void {
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
      this.anchor = value;
      this.load();
    }
  }

  get periodLabel(): string {
    const a = this.parse(this.anchor);

    switch (this.period) {
      case 'week': {
        const from = new Date(a);
        from.setDate(a.getDate() - ((a.getDay() + 6) % 7));
        const to = new Date(from);
        to.setDate(from.getDate() + 6);
        return `${this.dotted(this.fmt(from))} – ${this.dotted(this.fmt(to)).slice(5)}`;
      }
      case 'month': return `${a.getFullYear()}. ${MONTHS[a.getMonth()]}`;
      case 'year': return `${a.getFullYear()}`;
      default: return this.dotted(this.anchor);
    }
  }

  load(): void {
    this.loading = true;
    this.error = '';

    this.admin.getShowtimeOccupancy(this.period, this.anchor).subscribe({
      next: (data) => {
        this.data = data;
        this.loading = false;
      },
      error: (err) => {
        const errors = err?.error?.errors;
        this.error = (errors && (Object.values(errors) as string[][])[0]?.[0]) || 'A riport betöltése sikertelen.';
        this.loading = false;
      }
    });
  }

  /** CSV (Excelben megnyitható: UTF-8 BOM, pontosvesszős elválasztás). */
  exportCsv(): void {
    if (!this.data) return;

    const cell = (v: string | number): string => {
      const s = String(v ?? '');
      // Képlet-injektálás ellen: a képletnek látszó szöveget aposztróffal kezdjük
      const safe = /^[=+\-@\t\r]/.test(s) && Number.isNaN(Number(s)) ? `'${s}` : s;
      return /[;"\n\r]/.test(safe) ? `"${safe.replace(/"/g, '""')}"` : safe;
    };
    const line = (...cols: Array<string | number>) => cols.map(cell).join(';');

    const d = this.data;
    const lines = [
      line('Lement előadások', `${d.from} – ${d.to}`),
      line('Időpont', 'Előadás', 'Terem', 'Férőhely', 'Eladott jegy', 'Foglalt, át nem vett', 'Szabad', 'Kihasználtság (%)'),
      ...d.rows.map(r => line(
        new Date(r.starts_at).toLocaleString('hu-HU', { dateStyle: 'short', timeStyle: 'short' }),
        r.title ?? '', r.auditorium ?? '', r.capacity, r.sold, r.missed, r.free, r.occupancy
      )),
      line('Összesen', `${d.summary.showtimes} előadás`, '', d.summary.capacity, d.summary.sold, d.summary.missed, d.summary.free,
        d.summary.capacity > 0 ? Math.round((d.summary.sold / d.summary.capacity) * 1000) / 10 : 0)
    ];

    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `lement-eloadasok_${d.from}_${d.to}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }

  private fmt(d: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  }

  private parse(value: string): Date {
    const [y, m, d] = value.split('-').map(Number);
    return new Date(y, m - 1, d);
  }

  private dotted(value: string): string {
    return value.replace(/-/g, '.') + '.';
  }
}
