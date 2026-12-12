"""Task-aware evaluation engine for Clustering, Forecasting, Classification, and Regression."""

from __future__ import annotations

from typing import Any

import numpy as np
from sklearn.metrics import (
    accuracy_score,
    adjusted_rand_score,
    calinski_harabasz_score,
    classification_report,
    confusion_matrix,
    davies_bouldin_score,
    f1_score,
    mean_absolute_error,
    mean_squared_error,
    precision_score,
    r2_score,
    recall_score,
    silhouette_score,
)

from core.errors import ml_http_error

FEATURE_IMPORTANCE_LIMITATION = (
    "Feature importance berbasis impurity (MDI) pada Random Forest cenderung bias terhadap fitur "
    "berkardinalitas tinggi atau fitur yang saling berkorelasi; nilai ini menunjukkan kontribusi "
    "prediktif pada data latih, bukan hubungan sebab-akibat (kausalitas)."
)

FIXTURE_PROVENANCE_CLASSES = frozenset({"TEST_FIXTURE", "SIMULATED"})


def build_metric_metadata(
    *,
    task_type: str,
    split_strategy: str,
    train_samples: int,
    test_samples: int,
    units: dict[str, str],
    denominators: dict[str, int | str],
    methods: dict[str, str],
    dataset_classification: str | None = None,
) -> dict[str, Any]:
    """Attach standardized provenance, split, denominator, unit, and anti-misuse notes to metrics."""
    normalized_class = str(dataset_classification).strip().upper() if dataset_classification else None
    is_fixture = normalized_class in FIXTURE_PROVENANCE_CLASSES
    return {
        "task_type": task_type,
        "split_strategy": split_strategy,
        "train_samples": int(train_samples),
        "test_samples": int(test_samples),
        "units": units,
        "denominators": denominators,
        "calculation_methods": methods,
        "dataset_classification": normalized_class,
        "is_fixture_evaluation": is_fixture,
        "evaluation_status": "SOFTWARE_FIXTURE_VERIFICATION_ONLY" if is_fixture else "EVALUATED",
        "generalization_note": (
            "Metrik berasal dari fixture pengujian (TEST_FIXTURE/SIMULATED) dan hanya memverifikasi fungsi software, "
            "bukan kualitas ilmiah atau kelayakan operasional."
            if is_fixture
            else (
                "Clustering bersifat unsupervised tanpa held-out ground truth; metrik mencerminkan struktur partisi internal."
                if task_type == "clustering"
                else "Metrik utama dihitung pada data held-out (uji); metrik data latih dipisahkan dan tidak digunakan sebagai bukti generalisasi."
            )
        ),
    }


def compute_multiclass_brier_score(y_true: np.ndarray, y_prob: np.ndarray, n_classes: int) -> float | None:
    if len(y_true) == 0 or y_prob.shape[1] != n_classes:
        return None
    one_hot = np.eye(n_classes, dtype=float)[y_true]
    brier = float(np.mean(np.sum((y_prob - one_hot) ** 2, axis=1)))
    return round(brier, 4)


def compute_mape_safe(actual: np.ndarray, predicted: np.ndarray) -> dict[str, Any]:
    """Compute MAPE with explicit zero-actual protection and denominator accounting."""
    non_zero_mask = actual != 0
    total = int(len(actual))
    non_zero_count = int(np.sum(non_zero_mask))
    excluded_zero_count = total - non_zero_count
    if non_zero_count == 0:
        return {
            "mape": None,
            "denominator_count": 0,
            "excluded_zero_count": excluded_zero_count,
            "note": "MAPE tidak dapat dihitung karena seluruh nilai aktual bernilai nol.",
        }
    mape = float(
        np.mean(np.abs((actual[non_zero_mask] - predicted[non_zero_mask]) / actual[non_zero_mask])) * 100.0
    )
    note = (
        f"{excluded_zero_count} periode dengan nilai aktual nol dikecualikan dari perhitungan MAPE."
        if excluded_zero_count > 0
        else None
    )
    return {
        "mape": round(mape, 4),
        "denominator_count": non_zero_count,
        "excluded_zero_count": excluded_zero_count,
        "note": note,
    }


def evaluate_clustering_metrics(
    *,
    dataframe,
    selected_features: list[str],
    transformed: np.ndarray,
    labels: np.ndarray,
    inertia: float,
    pipeline_factory,
    feature_array: np.ndarray,
    n_clusters: int,
    label_prefix: str = "Kategori",
    cluster_centers_standardized: np.ndarray | None = None,
    dataset_classification: str | None = None,
) -> dict[str, Any]:
    """Evaluate K-Means clustering including imbalance, multi-seed ARI, centroid stability, and outliers."""
    unique_labels = sorted(set(int(v) for v in labels.tolist()))
    if len(unique_labels) < 2:
        raise ml_http_error(
            422,
            "EVALUATION_FAILED",
            "K-Means hanya membentuk kurang dari 2 cluster berbeda pada fitur dan data yang diberikan.",
        )

    n_samples = int(len(transformed))
    cluster_sizes = {str(int(cid)): int((labels == cid).sum()) for cid in unique_labels}
    counts_list = list(cluster_sizes.values())
    max_cluster = max(counts_list)
    min_cluster = min(counts_list)
    imbalance_ratio = round(max_cluster / min_cluster, 4) if min_cluster > 0 else None
    cluster_size_imbalance = {
        "max_cluster_size": int(max_cluster),
        "min_cluster_size": int(min_cluster),
        "imbalance_ratio": imbalance_ratio,
        "smallest_cluster_share": round(min_cluster / max(n_samples, 1), 4),
        "largest_cluster_share": round(max_cluster / max(n_samples, 1), 4),
        "imbalanced": bool(imbalance_ratio is not None and imbalance_ratio >= 3.0),
    }

    centroids_standardized = []
    centroids_original = []
    cluster_profiles = []
    centers_matrix = cluster_centers_standardized
    for cid in unique_labels:
        sub = dataframe[labels == cid]
        region_list = sub["nama_wilayah"].astype(str).tolist() if "nama_wilayah" in sub.columns else []
        cluster_name = f"{label_prefix} (Klaster {cid + 1})"
        orig_means = {feat: round(float(sub[feat].mean()), 4) for feat in selected_features}
        std_vals = (
            {
                feat: round(float(centers_matrix[cid][idx]), 4)
                for idx, feat in enumerate(selected_features)
                if idx < centers_matrix.shape[1]
            }
            if centers_matrix is not None and cid < len(centers_matrix)
            else {
                feat: round(float(np.mean(transformed[labels == cid, idx])), 4)
                for idx, feat in enumerate(selected_features)
                if idx < transformed.shape[1]
            }
        )
        dominant_feature = max(std_vals, key=lambda feature: abs(std_vals[feature])) if std_vals else None
        centroids_original.append({
            "cluster_id": int(cid),
            "cluster_name": cluster_name,
            "values": orig_means,
        })
        centroids_standardized.append({
            "cluster_id": int(cid),
            "cluster_name": cluster_name,
            "values": std_vals,
        })
        cluster_profiles.append({
            "cluster_id": int(cid),
            "cluster_name": cluster_name,
            "interpretation_label": (
                f"Centroid paling berbeda pada {dominant_feature}"
                if dominant_feature
                else "Baca nilai centroid fitur"
            ),
            "interpretation_note": (
                "Nomor cluster hanya identitas kelompok, bukan peringkat kesejahteraan atau risiko. "
                "Interpretasi mengacu pada nilai centroid tiap fitur."
            ),
            "count": int(len(sub)),
            "wilayah": region_list,
            "mean_features": orig_means,
            "standardized_centroid": std_vals,
        })

    assignments = []
    for row_idx in range(len(dataframe)):
        cid = int(labels[row_idx])
        center_vec = (
            centers_matrix[cid]
            if centers_matrix is not None and cid < len(centers_matrix)
            else np.mean(transformed[labels == cid], axis=0)
        )
        dist = float(np.linalg.norm(transformed[row_idx] - center_vec))
        item: dict[str, Any] = {
            "cluster_id": cid,
            "cluster_name": f"{label_prefix} (Klaster {cid + 1})",
            "centroid_distance": round(dist, 4),
        }
        if "kode_wilayah" in dataframe.columns:
            item["kode_wilayah"] = str(dataframe.iloc[row_idx]["kode_wilayah"])
        if "nama_wilayah" in dataframe.columns:
            item["nama_wilayah"] = str(dataframe.iloc[row_idx]["nama_wilayah"])
        for feat_idx, feat in enumerate(selected_features):
            item[feat] = round(float(feature_array[row_idx, feat_idx]), 4)
        assignments.append(item)

    # Multi-seed ARI and permutation-invariant centroid stability (nearest-centroid shift)
    base_centers = (
        np.asarray(centers_matrix, dtype=float)
        if centers_matrix is not None
        else np.asarray([np.mean(transformed[labels == cid], axis=0) for cid in unique_labels], dtype=float)
    )
    ari_scores: list[float] = []
    centroid_shifts: list[float] = []
    seeds = [7, 21, 42, 100, 123]
    for seed in seeds:
        probe_pipeline = pipeline_factory(n_clusters=n_clusters, random_state=seed)
        probe_labels = probe_pipeline.fit_predict(feature_array)
        ari_scores.append(float(adjusted_rand_score(labels, probe_labels)))
        probe_kmeans = probe_pipeline.named_steps.get("kmeans") if hasattr(probe_pipeline, "named_steps") else None
        if probe_kmeans is not None and hasattr(probe_kmeans, "cluster_centers_"):
            probe_centers = np.asarray(probe_kmeans.cluster_centers_, dtype=float)
            if probe_centers.shape == base_centers.shape:
                dists = [
                    float(np.min(np.linalg.norm(probe_centers - base_vec, axis=1)))
                    for base_vec in base_centers
                ]
                centroid_shifts.append(float(np.mean(dists)))

    mean_ari = round(float(np.mean(ari_scores)), 4)
    min_ari = round(float(np.min(ari_scores)), 4)
    mean_shift = round(float(np.mean(centroid_shifts)), 6) if centroid_shifts else None
    max_shift = round(float(np.max(centroid_shifts)), 6) if centroid_shifts else None

    centroid_stability = {
        "mean_centroid_shift_l2": mean_shift,
        "max_centroid_shift_l2": max_shift,
        "mean_ari": mean_ari,
        "min_ari": min_ari,
        "seeds_tested": seeds,
        "stable": bool(mean_ari >= 0.85 and (mean_shift is None or mean_shift <= 0.15)),
    }
    stability_summary = {
        "mean_ari": mean_ari,
        "min_ari": min_ari,
        "seeds_tested": seeds,
        "stable": bool(mean_ari >= 0.85),
        "note": f"Stabilitas partisi lintas {len(seeds)} seed berada pada rata-rata ARI {mean_ari} (min {min_ari}).",
    }

    iqr_outlier_counts: dict[str, int] = {}
    for col_idx, feat in enumerate(selected_features):
        col_vals = feature_array[:, col_idx].astype(float)
        if len(col_vals) >= 4:
            q1 = float(np.percentile(col_vals, 25))
            q3 = float(np.percentile(col_vals, 75))
            iqr = q3 - q1
            if iqr > 0:
                lo, hi = q1 - 1.5 * iqr, q3 + 1.5 * iqr
                cnt = int(np.sum((col_vals < lo) | (col_vals > hi)))
                if cnt > 0:
                    iqr_outlier_counts[feat] = cnt
    distances = [float(a["centroid_distance"]) for a in assignments]
    outlier_diagnostics = {
        "iqr_outlier_features": iqr_outlier_counts,
        "total_outlier_feature_hits": sum(iqr_outlier_counts.values()),
        "max_centroid_distance": round(float(np.max(distances)) if distances else 0.0, 4),
        "mean_centroid_distance": round(float(np.mean(distances)) if distances else 0.0, 4),
        "sensitivity_note": (
            "K-Means sensitif terhadap nilai ekstrem pada ruang fitur terstandar; "
            + (
                f"terdeteksi {sum(iqr_outlier_counts.values())} kemunculan outlier IQR pada fitur {list(iqr_outlier_counts.keys())}."
                if iqr_outlier_counts
                else "tidak ditemukan outlier IQR signifikan pada fitur terpilih."
            )
        ),
    }

    metric_notes: list[str] = []
    if n_samples <= len(unique_labels) or len(unique_labels) < 2:
        sil = None
        dbi = None
        chi = None
        metric_notes.append(
            "Metrik evaluasi klaster tidak valid karena jumlah sampel tidak lebih besar daripada jumlah klaster."
        )
    else:
        sil = round(float(silhouette_score(transformed, labels)), 4)
        dbi = round(float(davies_bouldin_score(transformed, labels)), 4)
        chi = round(float(calinski_harabasz_score(transformed, labels)), 4)

    evaluation_metadata = build_metric_metadata(
        task_type="clustering",
        split_strategy="unsupervised_full_dataset",
        train_samples=n_samples,
        test_samples=0,
        units={
            "silhouette_score": "index [-1, 1]",
            "davies_bouldin_index": "index [0, inf) (lower better)",
            "calinski_harabasz_score": "variance_ratio [0, inf) (higher better)",
            "inertia": "sum_squared_distance_standardized",
            "mean_ari": "adjusted_rand_index [-1, 1]",
        },
        denominators={
            "n_samples": n_samples,
            "n_clusters": len(unique_labels),
            "n_features": len(selected_features),
        },
        methods={
            "silhouette_score": "euclidean_on_standardized_features",
            "davies_bouldin_index": "sklearn.metrics.davies_bouldin_score",
            "calinski_harabasz_score": "sklearn.metrics.calinski_harabasz_score",
            "centroid_stability": "multi_seed_nearest_centroid_l2_and_ari",
        },
        dataset_classification=dataset_classification,
    )

    return {
        "inertia": round(float(inertia), 4),
        "silhouette_score": sil,
        "davies_bouldin_index": dbi,
        "calinski_harabasz_score": chi,
        "metric_notes": metric_notes,
        "mean_ari": mean_ari,
        "min_ari": min_ari,
        "stability_summary": stability_summary,
        "centroid_stability": centroid_stability,
        "cluster_size_imbalance": cluster_size_imbalance,
        "outlier_diagnostics": outlier_diagnostics,
        "non_ordinal_note": (
            "Nomor dan label klaster bersifat nominal/non-ordinal berdasarkan profil centroid terstandar (bukan peringkat baik-buruk)."
        ),
        "scaling_applied": True,
        "cluster_sizes": cluster_sizes,
        "cluster_distribution": cluster_sizes,
        "cluster_profiles": cluster_profiles,
        "centroids_original": centroids_original,
        "centroids_standardized": centroids_standardized,
        "assignments": assignments,
        "evaluation_split": {
            "split_strategy": "unsupervised_full_dataset",
            "train_samples": n_samples,
            "test_samples": 0,
        },
        "evaluation_metadata": evaluation_metadata,
    }


def evaluate_classification_metrics(
    *,
    y_train: np.ndarray,
    y_train_pred: np.ndarray,
    y_test: np.ndarray,
    y_test_pred: np.ndarray,
    class_labels: list[str],
    full_class_distribution: dict[str, int],
    split_strategy: str,
    y_prob: np.ndarray | None = None,
    feature_importance: list[dict[str, Any]] | None = None,
    dataset_classification: str | None = None,
) -> dict[str, Any]:
    """Evaluate supervised classification with strict separation of train vs held-out metrics."""
    n_classes = len(class_labels)
    train_acc = round(float(accuracy_score(y_train, y_train_pred)), 4)
    train_macro_f1 = round(float(f1_score(y_train, y_train_pred, average="macro", zero_division=0)), 4)

    test_acc = round(float(accuracy_score(y_test, y_test_pred)), 4)
    precision_w = round(float(precision_score(y_test, y_test_pred, average="weighted", zero_division=0)), 4)
    recall_w = round(float(recall_score(y_test, y_test_pred, average="weighted", zero_division=0)), 4)
    f1_w = round(float(f1_score(y_test, y_test_pred, average="weighted", zero_division=0)), 4)
    macro_precision = round(float(precision_score(y_test, y_test_pred, average="macro", zero_division=0)), 4)
    macro_recall = round(float(recall_score(y_test, y_test_pred, average="macro", zero_division=0)), 4)
    macro_f1 = round(float(f1_score(y_test, y_test_pred, average="macro", zero_division=0)), 4)
    cm = confusion_matrix(y_test, y_test_pred, labels=list(range(n_classes))).tolist()

    cls_rep = classification_report(
        y_test,
        y_test_pred,
        labels=list(range(n_classes)),
        target_names=class_labels,
        output_dict=True,
        zero_division=0,
    )
    per_class_metrics = {
        lbl: {
            "precision": round(float(cls_rep.get(lbl, {}).get("precision", 0.0)), 4),
            "recall": round(float(cls_rep.get(lbl, {}).get("recall", 0.0)), 4),
            "f1_score": round(float(cls_rep.get(lbl, {}).get("f1-score", 0.0)), 4),
            "support": int(cls_rep.get(lbl, {}).get("support", 0)),
        }
        for lbl in class_labels
    }

    max_cls_cnt = max(full_class_distribution.values()) if full_class_distribution else 0
    min_cls_cnt = min(full_class_distribution.values()) if full_class_distribution else 0
    imbalance_ratio = round(max_cls_cnt / min_cls_cnt, 2) if min_cls_cnt > 0 else None

    majority_idx = int(np.bincount(y_train).argmax())
    y_majority = np.full_like(y_test, fill_value=majority_idx)
    maj_acc = round(float(accuracy_score(y_test, y_majority)), 4)
    maj_macro_f1 = round(float(f1_score(y_test, y_majority, average="macro", zero_division=0)), 4)

    acc_gap = round(train_acc - test_acc, 4)
    f1_gap = round(train_macro_f1 - macro_f1, 4)

    brier = compute_multiclass_brier_score(y_test, y_prob, n_classes) if y_prob is not None else None

    evaluation_metadata = build_metric_metadata(
        task_type="classification",
        split_strategy=split_strategy,
        train_samples=int(len(y_train)),
        test_samples=int(len(y_test)),
        units={
            "accuracy": "proportion [0, 1]",
            "precision": "proportion [0, 1]",
            "recall": "proportion [0, 1]",
            "macro_f1": "proportion [0, 1]",
        },
        denominators={
            "train_samples": int(len(y_train)),
            "test_samples": int(len(y_test)),
            "n_classes": n_classes,
        },
        methods={
            "held_out_evaluation": split_strategy,
            "macro_averaging": "unweighted_mean_across_classes",
            "baseline": "majority_class_on_train_split",
        },
        dataset_classification=dataset_classification,
    )

    return {
        "accuracy": test_acc,
        "precision": precision_w,
        "recall": recall_w,
        "f1_score": f1_w,
        "macro_precision": macro_precision,
        "macro_recall": macro_recall,
        "macro_f1": macro_f1,
        "brier_score": brier,
        "per_class_metrics": per_class_metrics,
        "confusion_matrix": cm,
        "class_labels": class_labels,
        "class_distribution": full_class_distribution,
        "class_imbalance_analysis": {
            "majority_class": class_labels[majority_idx] if majority_idx < len(class_labels) else None,
            "imbalance_ratio": imbalance_ratio,
            "balanced_warning": bool(imbalance_ratio is not None and imbalance_ratio >= 3.0),
        },
        "baseline_comparison": {
            "baseline_type": "majority_class",
            "majority_class": class_labels[majority_idx] if majority_idx < len(class_labels) else None,
            "baseline_accuracy": maj_acc,
            "baseline_macro_f1": maj_macro_f1,
            "beats_baseline_accuracy": bool(test_acc > maj_acc),
            "beats_baseline_macro_f1": bool(macro_f1 > maj_macro_f1),
            "summary": (
                f"Accuracy {test_acc} vs Majority Baseline {maj_acc}; "
                f"Macro-F1 {macro_f1} vs Baseline Macro-F1 {maj_macro_f1}."
            ),
        },
        "training_metrics": {
            "accuracy": train_acc,
            "macro_f1": train_macro_f1,
            "note": "Metrik data latih hanya untuk diagnostik overfitting, bukan bukti generalisasi.",
        },
        "held_out_metrics": {
            "accuracy": test_acc,
            "macro_precision": macro_precision,
            "macro_recall": macro_recall,
            "macro_f1": macro_f1,
        },
        "overfitting_check": {
            "train_accuracy": train_acc,
            "test_accuracy": test_acc,
            "accuracy_gap": acc_gap,
            "train_macro_f1": train_macro_f1,
            "test_macro_f1": macro_f1,
            "macro_f1_gap": f1_gap,
            "risk": "HIGH" if acc_gap > 0.2 else ("MODERATE" if acc_gap > 0.1 else "LOW"),
        },
        "feature_importance": list(feature_importance or []),
        "feature_importance_limitation": FEATURE_IMPORTANCE_LIMITATION,
        "evaluation_split": {
            "split_strategy": split_strategy,
            "train_samples": int(len(y_train)),
            "test_samples": int(len(y_test)),
        },
        "evaluation_metadata": evaluation_metadata,
    }


def evaluate_regression_metrics(
    *,
    y_train: np.ndarray,
    y_train_pred: np.ndarray,
    y_test: np.ndarray,
    y_test_pred: np.ndarray,
    split_strategy: str,
    target_unit: str = "unit",
    feature_importance: list[dict[str, Any]] | None = None,
    dataset_classification: str | None = None,
) -> dict[str, Any]:
    """Evaluate supervised regression with strict separation of train vs held-out metrics."""
    train_mae = round(float(mean_absolute_error(y_train, y_train_pred)), 4)
    train_rmse = round(float(np.sqrt(mean_squared_error(y_train, y_train_pred))), 4)
    train_r2 = round(float(r2_score(y_train, y_train_pred)), 4) if len(y_train) >= 2 else None

    test_mae = round(float(mean_absolute_error(y_test, y_test_pred)), 4)
    test_rmse = round(float(np.sqrt(mean_squared_error(y_test, y_test_pred))), 4)
    test_r2 = round(float(r2_score(y_test, y_test_pred)), 4) if len(y_test) >= 2 else None

    y_mean_base = np.full_like(y_test, fill_value=float(np.mean(y_train)))
    y_med_base = np.full_like(y_test, fill_value=float(np.median(y_train)))
    mean_base_mae = round(float(mean_absolute_error(y_test, y_mean_base)), 4)
    mean_base_rmse = round(float(np.sqrt(mean_squared_error(y_test, y_mean_base))), 4)
    med_base_mae = round(float(mean_absolute_error(y_test, y_med_base)), 4)

    resid_arr = y_test - y_test_pred
    r2_gap = round(float(train_r2 - test_r2), 4) if (train_r2 is not None and test_r2 is not None) else None
    mae_gap = round(float(test_mae - train_mae), 4)

    evaluation_metadata = build_metric_metadata(
        task_type="regression",
        split_strategy=split_strategy,
        train_samples=int(len(y_train)),
        test_samples=int(len(y_test)),
        units={
            "mae": target_unit,
            "rmse": target_unit,
            "r2": "proportion (-inf, 1]",
        },
        denominators={
            "train_samples": int(len(y_train)),
            "test_samples": int(len(y_test)),
        },
        methods={
            "held_out_evaluation": split_strategy,
            "baseline": "train_mean_and_median_predictor",
        },
        dataset_classification=dataset_classification,
    )

    return {
        "mae": test_mae,
        "rmse": test_rmse,
        "r2": test_r2,
        "residual_analysis": {
            "mean": round(float(np.mean(resid_arr)), 4),
            "std": round(float(np.std(resid_arr)), 4),
            "abs_max": round(float(np.max(np.abs(resid_arr))), 4),
        },
        "baseline_comparison": {
            "baseline_type": "mean_and_median",
            "mean_baseline_mae": mean_base_mae,
            "mean_baseline_rmse": mean_base_rmse,
            "median_baseline_mae": med_base_mae,
            "beats_mean_baseline_mae": bool(test_mae < mean_base_mae),
            "beats_mean_baseline_rmse": bool(test_rmse < mean_base_rmse),
            "summary": f"RF MAE {test_mae} vs Mean Baseline MAE {mean_base_mae} (Median MAE {med_base_mae}).",
        },
        "training_metrics": {
            "mae": train_mae,
            "rmse": train_rmse,
            "r2": train_r2,
            "note": "Metrik data latih hanya untuk diagnostik overfitting, bukan bukti generalisasi.",
        },
        "held_out_metrics": {
            "mae": test_mae,
            "rmse": test_rmse,
            "r2": test_r2,
        },
        "overfitting_check": {
            "train_mae": train_mae,
            "test_mae": test_mae,
            "mae_gap": mae_gap,
            "train_rmse": train_rmse,
            "test_rmse": test_rmse,
            "train_r2": train_r2,
            "test_r2": test_r2,
            "r2_gap": r2_gap,
            "risk": "HIGH" if (r2_gap is not None and r2_gap > 0.25) else ("MODERATE" if (r2_gap is not None and r2_gap > 0.12) else "LOW"),
        },
        "feature_importance": list(feature_importance or []),
        "feature_importance_limitation": FEATURE_IMPORTANCE_LIMITATION,
        "evaluation_split": {
            "split_strategy": split_strategy,
            "train_samples": int(len(y_train)),
            "test_samples": int(len(y_test)),
        },
        "evaluation_metadata": evaluation_metadata,
    }


def evaluate_forecasting_metrics(
    *,
    actual: np.ndarray,
    predicted: np.ndarray,
    naive_predicted: np.ndarray,
    drift_predicted: np.ndarray,
    validation_method: str,
    train_samples: int,
    test_samples: int,
    frequency: str,
    target_unit: str = "jiwa",
    dataset_classification: str | None = None,
) -> dict[str, Any]:
    """Evaluate temporal forecasting against naive persistence and linear drift baselines."""
    agg_mae = round(float(mean_absolute_error(actual, predicted)), 4)
    agg_rmse = round(float(np.sqrt(mean_squared_error(actual, predicted))), 4)
    mape_info = compute_mape_safe(actual, predicted)

    naive_mae = round(float(mean_absolute_error(actual, naive_predicted)), 4)
    naive_rmse = round(float(np.sqrt(mean_squared_error(actual, naive_predicted))), 4)
    naive_mape = compute_mape_safe(actual, naive_predicted)["mape"]

    drift_mae = round(float(mean_absolute_error(actual, drift_predicted)), 4)
    drift_rmse = round(float(np.sqrt(mean_squared_error(actual, drift_predicted))), 4)
    drift_mape = compute_mape_safe(actual, drift_predicted)["mape"]

    beats_naive_mae = agg_mae <= naive_mae
    beats_naive_rmse = agg_rmse <= naive_rmse
    beats_drift_mae = agg_mae <= drift_mae

    evaluation_metadata = build_metric_metadata(
        task_type="forecasting",
        split_strategy=validation_method,
        train_samples=train_samples,
        test_samples=test_samples,
        units={
            "mae": target_unit,
            "rmse": target_unit,
            "mape": "percent",
        },
        denominators={
            "train_observations": train_samples,
            "test_observations": test_samples,
            "mape_non_zero_actuals": mape_info["denominator_count"],
            "mape_excluded_zero_actuals": mape_info["excluded_zero_count"],
            "frequency": frequency,
        },
        methods={
            "temporal_backtesting": validation_method,
            "mape": "zero_actual_protected_percentage_error",
            "baselines": "naive_last_value_and_linear_drift",
        },
        dataset_classification=dataset_classification,
    )

    return {
        "mae": agg_mae,
        "rmse": agg_rmse,
        "mape": mape_info["mape"],
        "mape_note": mape_info["note"],
        "mape_denominator_count": mape_info["denominator_count"],
        "held_out_metrics": {
            "mae": agg_mae,
            "rmse": agg_rmse,
            "mape": mape_info["mape"],
        },
        "baseline_comparison": {
            "sarimax": {"mae": agg_mae, "rmse": agg_rmse, "mape": mape_info["mape"]},
            "naive_last_value": {"mae": naive_mae, "rmse": naive_rmse, "mape": naive_mape},
            "drift_linear": {"mae": drift_mae, "rmse": drift_rmse, "mape": drift_mape},
            "beats_naive_mae": beats_naive_mae,
            "beats_naive_rmse": beats_naive_rmse,
            "beats_drift_mae": beats_drift_mae,
            "summary": (
                f"SARIMAX MAE {agg_mae} vs Naive Persistence MAE {naive_mae} dan Drift Linear MAE {drift_mae}. "
                + (
                    "SARIMAX mengungguli baseline naif pada evaluasi holdout."
                    if beats_naive_mae
                    else "SARIMAX belum mengungguli baseline naif/drift pada panjang deret saat ini."
                )
            ),
        },
        "evaluation_split": {
            "split_strategy": validation_method,
            "temporal_ordering_enforced": True,
            "random_split_used": False,
            "train_samples": train_samples,
            "test_samples": test_samples,
        },
        "evaluation_metadata": evaluation_metadata,
    }
