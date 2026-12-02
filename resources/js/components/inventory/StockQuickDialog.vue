<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import Dialog from 'primevue/dialog';
import InputNumber from 'primevue/inputnumber';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import Button from 'primevue/button';
import Message from 'primevue/message';
import { AxiosError } from 'axios';
import { inventoryApi, type Warehouse } from '@/services/inventory';
import type { Product } from '@/services/catalog';

/**
 * Cambiar el stock de un producto sin salir de la lista. Dos casos, que son
 * los de todos los días: llegó mercadería (se suma) o se contó y hay que
 * corregir (se deja la cantidad contada). Queda anotado en el kardex.
 */
const props = defineProps<{
    visible: boolean;
    product: Pick<Product, 'id' | 'name' | 'current_stock'> | null;
    /** Almacén ya elegido (pantalla de Stock): `current_stock` es lo que hay en él. */
    warehouse?: { id: number; name: string } | null;
}>();
const emit = defineEmits<{ 'update:visible': [boolean]; saved: [string] }>();

const MODES = [
    { value: 'add', icon: 'pi-plus-circle', title: 'Llegó mercadería', hint: 'Se suma a lo que hay' },
    { value: 'set', icon: 'pi-sliders-h', title: 'Corregir', hint: 'Conté y hay otra cantidad' },
] as const;

const mode = ref<'add' | 'set'>('add');
const quantity = ref<number | null>(null);
const notes = ref('');
const saving = ref(false);
const error = ref<string | null>(null);
const warehouses = ref<Warehouse[]>([]);
const warehouseId = ref<number | null>(null);

const current = computed(() => props.product?.current_stock ?? 0);
const several = computed(() => !props.warehouse && warehouses.value.length > 1);
/** Cómo quedará (con varios almacenes, «corregir» solo cambia el elegido: no se adelanta el total). */
const result = computed(() => {
    if (quantity.value === null) return null;
    if (mode.value === 'add') return current.value + quantity.value;
    return several.value ? null : quantity.value;
});
const canSave = computed(() => quantity.value !== null && (mode.value === 'set' || quantity.value > 0));

watch(
    () => props.visible,
    async (open) => {
        if (!open) return;
        mode.value = 'add';
        quantity.value = null;
        notes.value = '';
        error.value = null;
        if (!props.warehouse && !warehouses.value.length) {
            warehouses.value = await inventoryApi.warehouses();
            warehouseId.value = warehouses.value.find((w) => w.is_default)?.id ?? warehouses.value[0]?.id ?? null;
        }
    },
);

async function submit(): Promise<void> {
    if (!props.product || quantity.value === null || !canSave.value) return;
    saving.value = true;
    error.value = null;
    try {
        await inventoryApi.adjust({
            product_id: props.product.id,
            warehouse_id: props.warehouse?.id ?? (several.value ? warehouseId.value : null),
            mode: mode.value,
            quantity: quantity.value,
            notes: notes.value.trim() || undefined,
        });
        emit('saved', mode.value === 'add' ? `Se sumaron ${quantity.value} a «${props.product.name}»` : `Stock de «${props.product.name}» corregido`);
    } catch (e) {
        const ax = e as AxiosError<{ errors?: Record<string, string[]>; message?: string }>;
        error.value = Object.values(ax.response?.data?.errors ?? {})[0]?.[0] ?? ax.response?.data?.message ?? 'No se pudo cambiar el stock.';
    } finally {
        saving.value = false;
    }
}

const close = () => emit('update:visible', false);
</script>

<template>
    <Dialog :visible="visible" modal header="Stock" :style="{ width: '440px' }" :breakpoints="{ '480px': '96vw' }" @update:visible="close">
        <form class="space-y-4" @submit.prevent="submit">
            <div class="flex items-center justify-between gap-3 rounded-xl border border-[var(--surface-border)] p-3">
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium">{{ product?.name }}</p>
                    <p v-if="warehouse" class="text-xs text-slate-400">{{ warehouse.name }}</p>
                </div>
                <p class="shrink-0 text-sm text-slate-500">
                    Ahora hay <span class="text-lg font-bold text-slate-800 dark:text-slate-100">{{ current }}</span>
                </p>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <button
                    v-for="option in MODES"
                    :key="option.value"
                    type="button"
                    class="rounded-xl border p-3 text-left transition"
                    :class="mode === option.value ? 'border-emerald-400 bg-emerald-50 dark:border-emerald-500/50 dark:bg-emerald-500/10' : 'border-[var(--surface-border)] hover:border-slate-400'"
                    @click="mode = option.value"
                >
                    <span class="flex items-center gap-2 text-sm font-semibold"><i :class="['pi', option.icon]"></i> {{ option.title }}</span>
                    <span class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">{{ option.hint }}</span>
                </button>
            </div>

            <div v-if="several">
                <label class="mb-1 block text-sm font-medium">Almacén</label>
                <Select v-model="warehouseId" :options="warehouses" option-label="name" option-value="id" class="w-full" />
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium" for="sq-quantity">
                    {{ mode === 'add' ? '¿Cuántas unidades llegaron?' : several ? '¿Cuántas hay en ese almacén?' : '¿Cuántas hay en total?' }}
                </label>
                <InputNumber input-id="sq-quantity" v-model="quantity" class="w-full" :min="0" :max="999999" :max-fraction-digits="2" show-buttons autofocus />
                <p v-if="result !== null" class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Quedará en <strong>{{ result }}</strong>.
                    <template v-if="result <= 0"> En la web se verá «Agotado».</template>
                </p>
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium" for="sq-notes">Motivo <span class="font-normal text-slate-400">(opcional)</span></label>
                <InputText id="sq-notes" v-model="notes" class="w-full" maxlength="255" :placeholder="mode === 'add' ? 'Ej.: pedido del proveedor' : 'Ej.: conteo, merma, vencido'" />
            </div>

            <Message v-if="error" severity="error" size="small" variant="simple">{{ error }}</Message>
            <!-- Enter guarda, como el botón. -->
            <button type="submit" class="hidden"></button>
        </form>

        <template #footer>
            <Button label="Cancelar" text @click="close" />
            <Button :label="mode === 'add' ? 'Sumar al stock' : 'Guardar cantidad'" icon="pi pi-check" :loading="saving" :disabled="!canSave" @click="submit" />
        </template>
    </Dialog>
</template>
