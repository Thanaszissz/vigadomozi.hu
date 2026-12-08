import { Component, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { AdminService, BlacklistCustomer, BlacklistIncident } from '../../../../services/admin.service';

@Component({
  selector: 'app-blacklist-admin',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './blacklist-admin.component.html',
  styleUrls: ['./blacklist-admin.component.css']
})
export class BlacklistAdminComponent implements OnInit {
  customers: BlacklistCustomer[] = [];
  threshold = 3;
  loading = false;
  error: string | null = null;
  successMessage: string | null = null;
  search = '';
  onlyNotorious = false;
  expanded = new Set<string>();

  constructor(private adminService: AdminService, private router: Router) {}

  ngOnInit(): void {
    this.load();
  }

  load(): void {
    this.loading = true;
    this.error = null;

    this.adminService.getBlacklist().subscribe({
      next: (response) => {
        this.customers = response.customers;
        this.threshold = response.notorious_after;
        this.loading = false;
      },
      error: (err) => {
        this.error = err?.error?.message || 'A fekete lista betöltése sikertelen.';
        this.loading = false;
      }
    });
  }

  get filtered(): BlacklistCustomer[] {
    const words = this.search.trim().toLowerCase().split(/\s+/).filter(Boolean);

    return this.customers.filter(c => {
      if (this.onlyNotorious && !c.notorious) return false;
      const haystack = `${c.name ?? ''} ${c.email} ${c.phone ?? ''}`.toLowerCase();
      return words.every(w => haystack.includes(w));
    });
  }

  get notoriousCount(): number {
    return this.customers.filter(c => c.notorious).length;
  }

  toggle(customer: BlacklistCustomer): void {
    if (this.expanded.has(customer.email)) {
      this.expanded.delete(customer.email);
    } else {
      this.expanded.add(customer.email);
    }
  }

  dismiss(customer: BlacklistCustomer, incident: BlacklistIncident): void {
    const label = incident.program_title ? `„${incident.program_title}”` : `#${incident.reservation_id}`;
    if (!confirm(`Visszavonja ${customer.email} ${label} foglalásának bejegyzését? (Pl. mégis átvette a jegyet.)`)) return;

    this.adminService.dismissNoShow(incident.id).subscribe({
      next: () => this.afterChange('A bejegyzés visszavonva.'),
      error: (err) => (this.error = err?.error?.message || 'A visszavonás sikertelen.')
    });
  }

  remove(customer: BlacklistCustomer): void {
    if (!confirm(`Biztosan törli ${customer.email} címet a fekete listáról? Az összes bejegyzése visszavonásra kerül.`)) return;

    this.adminService.removeFromBlacklist(customer.email).subscribe({
      next: () => this.afterChange('A vásárló törölve a fekete listáról.'),
      error: (err) => (this.error = err?.error?.message || 'A törlés sikertelen.')
    });
  }

  private afterChange(message: string): void {
    this.successMessage = message;
    this.load();
    setTimeout(() => (this.successMessage = null), 3000);
  }

  goBack(): void {
    this.router.navigate(['/admin/dashboard']);
  }
}
