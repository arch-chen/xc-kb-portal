<?php $isData = $e['kind'] === 'datatable'; $cells = $sheet ? sheet_cells($sheet) : []; $rows = $sheet ? (int)$sheet['row_count'] : 0; $cols = $sheet ? (int)$sheet['col_count'] : 0; ?>
<div class="crumbs"><a href="<?= e(u('g',['slug'=>$group['slug']])) ?>"><?= e($group['name']) ?></a><span>/</span><span class="crumb-cur"><?= e($e['title']) ?></span></div>
<section class="page-head"><div><h1 class="page-title"><?= e($e['title']) ?></h1><p class="page-desc"><?= $isData ? '数据表 · 字段与记录' : '表格 · 单元格数据' ?></p></div></section>
<section class="panel standalone-sheet">
<?php if (!$isData): ?><div class="sheet-grid-wrap"><table class="sheet-grid"><tbody><?php for($r=0;$r<$rows;$r++): ?><tr><th><?= $r+1 ?></th><?php for($c=0;$c<$cols;$c++): ?><td><?= e((string)($cells[$r][$c]??'')) ?></td><?php endfor; ?></tr><?php endfor; ?></tbody></table></div>
<?php else: ?><div class="data-table-wrap"><table class="data-table"><thead><tr><?php foreach($fields as $f): ?><th><?= e($f['field_name']) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($records as $rec): $d=data_table_record_data($rec); ?><tr><?php foreach($fields as $f): ?><td><?= e((string)($d[(string)$f['id']]??$d[$f['field_name']]??'')) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
