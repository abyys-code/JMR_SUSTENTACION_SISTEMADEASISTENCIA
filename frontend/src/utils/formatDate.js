/** Solo presentación: las fechas SQL/ISO conservan su día original. */
export function formatearFecha(value) {
  if (!value) return '-';
  const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})(?:$|[ T])/);
  if (match) return `${match[3]}/${match[2]}/${match[1]}`;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '-' : new Intl.DateTimeFormat('es-PE', {day:'2-digit',month:'2-digit',year:'numeric',timeZone:'America/Lima'}).format(date);
}
export function formatearHora(value) {
  if (!value) return '-';
  const match=String(value).match(/(?:^|[ T])(\d{2}:\d{2})(?::\d{2})?/);
  return match ? match[1] : '-';
}
export function formatearFechaHora(value) { return value ? `${formatearFecha(value)} ${formatearHora(value)}` : '-'; }
export function obtenerFechaActualTexto() { return formatearFecha(new Date()); }
export function fechaISO(text) {
  const m=text.match(/^(\d{2})\/(\d{2})\/(\d{4})$/); if(!m)return '';
  const iso=`${m[3]}-${m[2]}-${m[1]}`,d=new Date(`${iso}T12:00:00Z`);
  return !Number.isNaN(d.getTime())&&d.toISOString().slice(0,10)===iso ? iso : '';
}
