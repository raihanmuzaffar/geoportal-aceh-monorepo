"""Reusable ML Core modules for Geoportal Aceh (Stage 7O-ML-A)."""

from core.errors import CANONICAL_ERROR_CODES, ml_http_error, sanitize_error_message
from core.evaluation import (
    FEATURE_IMPORTANCE_LIMITATION,
    build_metric_metadata,
    evaluate_classification_metrics,
    evaluate_clustering_metrics,
    evaluate_forecasting_metrics,
    evaluate_regression_metrics,
)
from core.preprocessing import (
    PreprocessingResult,
    analyze_missing_values,
    build_tabular_preprocessor,
    detect_data_leakage,
    detect_pii_in_dataframe,
    prepare_inference_frame,
    prepare_training_frame,
    validate_dataset_schema,
    validate_input_rows,
)

__all__ = [
    "CANONICAL_ERROR_CODES",
    "FEATURE_IMPORTANCE_LIMITATION",
    "PreprocessingResult",
    "analyze_missing_values",
    "build_metric_metadata",
    "build_tabular_preprocessor",
    "detect_data_leakage",
    "detect_pii_in_dataframe",
    "evaluate_classification_metrics",
    "evaluate_clustering_metrics",
    "evaluate_forecasting_metrics",
    "evaluate_regression_metrics",
    "ml_http_error",
    "prepare_inference_frame",
    "prepare_training_frame",
    "sanitize_error_message",
    "validate_dataset_schema",
    "validate_input_rows",
]
