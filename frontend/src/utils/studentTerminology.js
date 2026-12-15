// Solo cambia los textos visibles; los identificadores de API y los estados guardados se conservan.
const messages = new Map([
  ['Selecciona un valor válido para matrícula.', 'Selecciona un registro de estudiante válido.'],
  ['La solicitud contiene matrículas repetidas.', 'La solicitud contiene registros de estudiantes repetidos.'],
  ['La matrícula no corresponde a la sección y año seleccionados.', 'El registro del estudiante no corresponde a la sección y año seleccionados.'],
  ['El estudiante debe estar activo y matriculado en esa fecha.', 'El estudiante debe estar activo y registrado en la sección para esa fecha.'],
  ['El estudiante no tiene una matrícula vigente para hoy.', 'El estudiante no tiene un registro vigente en una sección para hoy.'],
  ['El año seleccionado no admite matrículas.', 'El año seleccionado no admite nuevos registros de estudiantes.'],
  ['El año tiene matrículas. Conserva sus fechas para no reinterpretar el historial.', 'El año tiene estudiantes registrados. Conserva sus fechas para no reinterpretar el historial.'],
  ['La sección tiene matrículas en este periodo. Revisa su distribución antes de retirarla.', 'La sección tiene estudiantes registrados en este periodo. Revisa su distribución antes de retirarla.'],
  ['Falta la matrícula académica.', 'Falta la ubicación académica del estudiante.'],
  ['El estado inicial de matrícula es MATRICULADO.', 'El registro inicial del estudiante debe estar activo.'],
  ['La fecha de matrícula la asigna el servidor al guardar.', 'La fecha de registro la asigna el servidor al guardar.'],
  ['La edición no permite cambiar matrículas históricas ni crear una nueva.', 'La edición no permite cambiar registros académicos históricos ni crear uno nuevo.'],
  ['El año escolar no admite nuevas matrículas.', 'El año escolar no admite nuevos registros de estudiantes.'],
  ['Existe una matrícula diferente en este año; revísala antes de importar.', 'Existe un registro académico diferente en este año; revísalo antes de importar.'],
]);

export const studentMessage = message => messages.get(message) ?? message;
export const studentRecordState = state => state === 'MATRICULADO' ? 'Registrado' : state;

export function studentErrorDetails(value) {
  if (typeof value === 'string') return studentMessage(value);
  if (Array.isArray(value)) return value.map(studentErrorDetails);
  if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, studentErrorDetails(item)]));
  return value;
}
